<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\DependencyInjection;

use Doctrine\ODM\MongoDB\Configuration as ODMConfiguration;
use Doctrine\ODM\MongoDB\Repository\DefaultGridFSRepository;
use Doctrine\ODM\MongoDB\Repository\DocumentRepository;
use InvalidArgumentException;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\ExprBuilder;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

use function count;
use function defined;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function method_exists;
use function preg_match;

use const JSON_THROW_ON_ERROR;
use const PHP_VERSION_ID;

/**
 * FrameworkExtension configuration structure.
 *
 * @internal Since 5.5. This class must not be used outside the DoctrineMongoDBBundle package.
 */
class Configuration implements ConfigurationInterface
{
    /**
     * Generates the configuration tree builder.
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('doctrine_mongodb');
        $rootNode    = $treeBuilder->getRootNode();

        $this->addDocumentManagersSection($rootNode);
        $this->addConnectionsSection($rootNode);
        $this->addResolveTargetDocumentsSection($rootNode);
        $this->addTypesSection($rootNode);

        $rootNode
            ->children()
                ->scalarNode('proxy_namespace')->defaultValue('MongoDBODMProxies')->end()
                ->scalarNode('proxy_dir')->defaultValue('%kernel.cache_dir%/doctrine/odm/mongodb/Proxies')->end()
                ->booleanNode('enable_native_lazy_objects')
                    ->defaultValue(PHP_VERSION_ID >= 80400 && method_exists(ODMConfiguration::class, 'setUseNativeLazyObject'))
                    ->info('Requires PHP 8.4+ and doctrine/mongodb-odm 2.14+')
                    ->setDeprecated('doctrine/mongodb-odm-bundle', '5.4', 'The "%node%" option is deprecated and will be removed in 6.0. Native Lazy Objects are enable by default when using PHP 8.4+ and doctrine/mongodb-odm 2.14+.')
                    ->validate()
                        ->ifTrue()
                        ->then(static function (): void {
                            if (PHP_VERSION_ID < 80400) {
                                throw new InvalidArgumentException('Native lazy objects require PHP 8.4 or higher.');
                            }

                            if (! method_exists(ODMConfiguration::class, 'setUseNativeLazyObject')) {
                                throw new InvalidArgumentException('Native lazy objects require doctrine/mongodb-odm 2.14 or higher.');
                            }
                        })
                    ->end()
                ->end()
                ->booleanNode('enable_lazy_ghost_objects')
                    ->defaultValue(method_exists(ODMConfiguration::class, 'setUseLazyGhostObject'))
                    ->info('Requires doctrine/mongodb-odm 2.10+')
                    ->setDeprecated('doctrine/mongodb-odm-bundle', '5.4', 'The "%node%" option is deprecated and will be removed in 6.0. Symfony Lazy Ghost Objects are enabled by default with doctrine/mongodb-odm 2.10+.')
                    ->validate()
                        ->ifTrue()
                        ->then(static function (): void {
                            if (! method_exists(ODMConfiguration::class, 'setUseLazyGhostObject')) {
                                throw new InvalidArgumentException('Lazy ghost objects require doctrine/mongodb-odm 2.10 or higher.');
                            }
                        })
                    ->end()
                ->end()
                ->append(self::booleanShorthandNode(
                    'auto_generate_proxy_classes',
                    ODMConfiguration::AUTOGENERATE_EVAL,
                    ODMConfiguration::AUTOGENERATE_FILE_NOT_EXISTS,
                ))
                ->scalarNode('hydrator_namespace')->defaultValue('Hydrators')->end()
                ->scalarNode('hydrator_dir')->defaultValue('%kernel.cache_dir%/doctrine/odm/mongodb/Hydrators')->end()
                ->append(self::booleanShorthandNode(
                    'auto_generate_hydrator_classes',
                    ODMConfiguration::AUTOGENERATE_NEVER,
                    ODMConfiguration::AUTOGENERATE_ALWAYS,
                ))
                ->scalarNode('persistent_collection_namespace')->defaultValue('PersistentCollections')->end()
                ->scalarNode('persistent_collection_dir')->defaultValue('%kernel.cache_dir%/doctrine/odm/mongodb/PersistentCollections')->end()
                ->scalarNode('auto_generate_persistent_collection_classes')->defaultValue(ODMConfiguration::AUTOGENERATE_NEVER)->end()
                ->scalarNode('default_document_manager')->end()
                ->scalarNode('default_connection')->end()
                ->scalarNode('default_database')->defaultValue('default')->end()
                ->arrayNode('default_commit_options')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('j')->end()
                        ->integerNode('timeout')->end()
                        ->scalarNode('w')->end()
                        ->integerNode('wtimeout')->end()
                    ->end()
                ->end()
                ->arrayNode('controller_resolver')
                    ->canBeDisabled()
                    ->children()
                        ->booleanNode('auto_mapping')
                            ->defaultTrue()
                            ->info('Set to false to disable using route placeholders as lookup criteria when the object id doesn\'t match the argument name')
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $treeBuilder;
    }

    /**
     * Builds a scalar node whose boolean shorthands are normalized to ODM constants.
     *
     * The true shorthand is normalized to $trueValue, the false shorthand to
     * $defaultValue, and any other value is left unchanged.
     *
     * The typed ifTrue() and ifFalse() conditions declare the "bool" type so that
     * a configuration schema generator can emit the exact type. They are only
     * available with symfony/config 7.4 and later, so older versions fall back to
     * a single always() condition.
     */
    private static function booleanShorthandNode(string $name, int $defaultValue, int $trueValue): ScalarNodeDefinition
    {
        $node = (new ScalarNodeDefinition($name))->defaultValue($defaultValue);

        if (defined(ExprBuilder::class . '::TYPE_BOOL')) {
            $node
                ->beforeNormalization()->ifTrue()->then(static fn () => $trueValue)->end()
                ->beforeNormalization()->ifFalse()->then(static fn () => $defaultValue)->end();

            return $node;
        }

        $node->beforeNormalization()->always(static function ($v) use ($defaultValue, $trueValue) {
            if ($v === true) {
                return $trueValue;
            }

            if ($v === false) {
                return $defaultValue;
            }

            return $v;
        })->end();

        return $node;
    }

    /**
     * Adds the "document_managers" config section.
     */
    private function addDocumentManagersSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->fixXmlConfig('document_manager')
            ->children()
                ->arrayNode('document_managers')
                    ->useAttributeAsKey('id')
                    ->requiresAtLeastOneElement()
                    ->prototype('array')
                        ->treatNullLike([])
                        ->fixXmlConfig('filter')
                        ->children()
                            ->scalarNode('connection')->end()
                            ->scalarNode('database')->end()
                            ->booleanNode('logging')->defaultValue('%kernel.debug%')->end()
                            ->arrayNode('profiler')
                                ->addDefaultsIfNotSet()
                                ->treatTrueLike(['enabled' => true])
                                ->treatFalseLike(['enabled' => false])
                                ->children()
                                    ->booleanNode('enabled')->defaultValue('%kernel.debug%')->end()
                                    ->booleanNode('pretty')->defaultValue('%kernel.debug%')->end()
                                ->end()
                            ->end()
                            ->scalarNode('default_document_repository_class')->defaultValue(DocumentRepository::class)->end()
                            ->scalarNode('default_gridfs_repository_class')->defaultValue(DefaultGridFSRepository::class)->end()
                            ->scalarNode('repository_factory')->defaultValue('doctrine_mongodb.odm.container_repository_factory')->end()
                            ->scalarNode('persistent_collection_factory')->defaultNull()->end()
                            ->booleanNode('auto_mapping')->defaultFalse()->end()
                            ->booleanNode('auto_discover_documents')->defaultNull()->info('Registers the document classes discovered by the container scan, removing the need for explicit "mappings". When not set on any manager, enabled for the default document manager if it configures neither "mappings" nor "auto_mapping", provided the feature requirements are met.')->end()
                            ->arrayNode('filters')
                                ->useAttributeAsKey('name')
                                ->prototype('array')
                                    ->fixXmlConfig('parameter')
                                    ->beforeNormalization()
                                        ->ifString()
                                        ->then(static function ($v) {
                                            return ['class' => $v];
                                        })
                                    ->end()
                                    ->beforeNormalization()
                                        // The content of the XML node is returned as the "value" key so we need to rename it
                                        ->ifTrue(static function ($v): bool {
                                            return is_array($v) && isset($v['value']);
                                        })
                                        ->then(static function ($v) {
                                            $v['class'] = $v['value'];
                                            unset($v['value']);

                                            return $v;
                                        })
                                    ->end()
                                    ->children()
                                        ->scalarNode('class')->isRequired()->end()
                                        ->booleanNode('enabled')->defaultFalse()->end()
                                        ->arrayNode('parameters')
                                            ->treatNullLike([])
                                            ->useAttributeAsKey('name')
                                            ->prototype('variable')
                                                ->beforeNormalization()
                                                    // Detect JSON object and array syntax (for XML)
                                                    ->ifTrue(static function ($v): bool {
                                                        return is_string($v) && (preg_match('/\[.*\]/', $v) || preg_match('/\{.*\}/', $v));
                                                    })
                                                    // Decode objects to associative arrays for consistency with YAML
                                                    ->then(static function ($v) {
                                                        return json_decode($v, true);
                                                    })
                                                ->end()
                                            ->end()
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                            ->arrayNode('metadata_cache_driver')
                                ->addDefaultsIfNotSet()
                                ->beforeNormalization()
                                    ->ifString()
                                    ->then(static function ($v) {
                                        return ['type' => $v];
                                    })
                                ->end()
                                ->children()
                                    ->scalarNode('type')->defaultValue('array')->end()
                                    ->scalarNode('class')->end()
                                    ->scalarNode('host')->end()
                                    ->integerNode('port')->end()
                                    ->scalarNode('instance_class')->end()
                                    ->scalarNode('id')->end()
                                    ->scalarNode('namespace')->end()
                                ->end()
                            ->end()
                            ->booleanNode('use_transactional_flush')->defaultFalse()->end()
                        ->end()
                        ->fixXmlConfig('mapping')
                        ->children()
                            ->arrayNode('mappings')
                                ->useAttributeAsKey('name')
                                ->prototype('array')
                                    ->beforeNormalization()
                                        ->ifString()
                                        ->then(static function ($v) {
                                            return ['type' => $v];
                                        })
                                    ->end()
                                    ->treatNullLike([])
                                    ->treatFalseLike(['mapping' => false])
                                    ->performNoDeepMerging()
                                    ->children()
                                        ->scalarNode('mapping')->defaultValue(true)->end()
                                        ->scalarNode('type')->end()
                                        ->scalarNode('dir')->end()
                                        ->scalarNode('prefix')->end()
                                        ->scalarNode('alias')->end()
                                        ->booleanNode('is_bundle')->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the "connections" config section.
     */
    private function addConnectionsSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->fixXmlConfig('connection')
            ->children()
                ->arrayNode('connections')
                    ->requiresAtLeastOneElement()
                    ->useAttributeAsKey('id')
                    ->prototype('array')
                        ->performNoDeepMerging()
                        ->children()
                            ->scalarNode('server')->end()
                            ->arrayNode('options')
                                ->performNoDeepMerging()
                                ->children()
                                    ->enumNode('authMechanism')
                                        ->values(['SCRAM-SHA-1', 'SCRAM-SHA-256', 'MONGODB-CR', 'MONGODB-X509', 'PLAIN', 'GSSAPI'])
                                    ->end()
                                    ->integerNode('connectTimeoutMS')->end()
                                    ->scalarNode('db')->end()
                                    ->scalarNode('authSource')
                                        ->validate()->ifNull()->thenUnset()->end()
                                    ->end()
                                    ->booleanNode('journal')->end()
                                    ->scalarNode('password')
                                        ->validate()->ifNull()->thenUnset()->end()
                                    ->end()
                                    ->enumNode('readPreference')
                                        ->values(['primary', 'primaryPreferred', 'secondary', 'secondaryPreferred', 'nearest'])
                                    ->end()
                                    ->arrayNode('readPreferenceTags')
                                        ->performNoDeepMerging()
                                        ->prototype('array')
                                            ->beforeNormalization()
                                                // Handle readPreferenceTag XML nodes
                                                ->ifTrue(static function ($v): bool {
                                                    return isset($v['readPreferenceTag']);
                                                })
                                                ->then(static function ($v) {
                                                    // Equivalent of fixXmlConfig() for inner node
                                                    if (isset($v['readPreferenceTag']['name'])) {
                                                        $v['readPreferenceTag'] = [$v['readPreferenceTag']];
                                                    }

                                                    return $v['readPreferenceTag'];
                                                })
                                            ->end()
                                            ->useAttributeAsKey('name')
                                            ->prototype('scalar')->end()
                                        ->end()
                                    ->end()
                                    ->scalarNode('replicaSet')
                                        ->validate()
                                            ->ifNull()->thenUnset()
                                        ->end()
                                        ->validate()
                                            ->ifTrue(static function ($v): bool {
                                                return ! is_string($v) && $v !== null;
                                            })->thenInvalid('The replicaSet option must be a string or null.')
                                        ->end()
                                    ->end()
                                    ->integerNode('socketTimeoutMS')->end()
                                    ->booleanNode('ssl')->end()
                                    ->booleanNode('tls')->end()
                                    ->booleanNode('tlsAllowInvalidCertificates')->end()
                                    ->booleanNode('tlsAllowInvalidHostnames')->end()
                                    ->scalarNode('tlsCAFile')->end()
                                    ->scalarNode('tlsCertificateKeyFile')->end()
                                    ->scalarNode('tlsCertificateKeyFilePassword')->end()
                                    ->booleanNode('tlsDisableCertificateRevocationCheck')->end()
                                    ->booleanNode('tlsDisableOCSPEndpointCheck')->end()
                                    ->booleanNode('tlsInsecure')->end()
                                    ->scalarNode('username')
                                        ->validate()->ifNull()->thenUnset()->end()
                                    ->end()
                                    ->booleanNode('retryReads')->end()
                                    ->booleanNode('retryWrites')->end()
                                    ->scalarNode('w')->end()
                                    ->integerNode('wTimeoutMS')->end()
                                ->end()
                                ->validate()
                                    ->ifTrue(static function ($v): bool {
                                        return count($v['readPreferenceTags']) === 0;
                                    })
                                    ->then(static function ($v) {
                                        unset($v['readPreferenceTags']);

                                        return $v;
                                    })
                                ->end()
                            ->end()
                            ->arrayNode('driver_options')
                                ->performNoDeepMerging()
                                ->children()
                                    ->scalarNode('context')
                                        ->defaultNull()
                                        ->setDeprecated('doctrine/mongodb-odm-bundle', '5.4', 'The "context" driver option is deprecated and will be removed in 3.0. This option is ignored by the MongoDB driver version 2.')
                                    ->end()
                                ->end()
                            ->end()
                            ->arrayNode('autoEncryption')
                                ->children()
                                    ->booleanNode('bypassAutoEncryption')->end()
                                    ->scalarNode('keyVaultClient')->end()
                                    ->scalarNode('keyVaultNamespace')
                                        ->validate()
                                            ->ifTrue(static fn ($v) => ! preg_match('/^.+\..+$/', $v))
                                            ->thenInvalid('Invalid keyVaultNamespace format. It should be "database.collection".')
                                        ->end()
                                    ->end()
                                    ->arrayNode('masterKey')
                                        ->prototype('variable')->end()
                                    ->end()
                                    ->arrayNode('kmsProvider')
                                        ->isRequired()
                                        ->children()
                                            ->scalarNode('type')
                                                ->isRequired()
                                                ->validate()
                                                    ->ifTrue(static fn ($v) => ! in_array($v, ['aws', 'azure', 'gcp', 'kmip', 'local'], true))
                                                    ->thenInvalid('Invalid KMS provider type "%s". Valid values are "aws", "azure", "gcp", "kmip", or "local".')
                                                ->end()
                                            ->end()
                                            // AWS
                                            ->scalarNode('accessKeyId')->end()
                                            ->scalarNode('secretAccessKey')->end()
                                            ->scalarNode('sessionToken')->end()
                                            // Azure
                                            ->scalarNode('tenantId')->end()
                                            ->scalarNode('clientId')->end()
                                            ->scalarNode('clientSecret')->end()
                                            ->scalarNode('keyVaultEndpoint')->end()
                                            ->scalarNode('identityPlatformEndpoint')->end()
                                            ->scalarNode('keyName')->end()
                                            ->scalarNode('keyVersion')->end()
                                            // GCP
                                            ->scalarNode('email')->end()
                                            ->scalarNode('privateKey')->end()
                                            ->scalarNode('endpoint')->end()
                                            ->scalarNode('projectId')->end()
                                            ->scalarNode('location')->end()
                                            ->scalarNode('keyRing')->end()
                                            // Attribute already present for another KMS type
                                            //->scalarNode('keyName')->end()
                                            //->scalarNode('keyVersion')->end()
                                            // KMIP
                                            //->scalarNode('endpoint')->end()
                                            // Local
                                            ->scalarNode('key')->end()
                                        ->end()
                                    ->end()
                                    ->arrayNode('schemaMap')
                                        ->prototype('variable')->end()
                                    ->end()
                                    ->arrayNode('encryptedFieldsMap')
                                        ->useAttributeAsKey('name', false)
                                        ->beforeNormalization()
                                            ->ifString()
                                            // Create a PHP array representation of the Extended BSON that is later
                                            // converted to JSON string to create a BSON document from this JSON.
                                            // This lets the DI dumper transform the parameters in the string and dump it.
                                            ->then(static fn ($v) => json_decode($v, true, 512, JSON_THROW_ON_ERROR))
                                        ->end()
                                        ->prototype('array')
                                            ->children()
                                                ->arrayNode('fields')
                                                    ->prototype('array')
                                                        ->children()
                                                            ->scalarNode('path')->isRequired()->cannotBeEmpty()->end()
                                                            ->scalarNode('bsonType')->isRequired()->cannotBeEmpty()->end()
                                                            ->variableNode('keyId')->isRequired()->cannotBeEmpty()->end()
                                                            ->arrayNode('queries')
                                                                ->children()
                                                                    ->scalarNode('queryType')->isRequired()->cannotBeEmpty()->end()
                                                                    ->variableNode('min')->end()
                                                                    ->variableNode('max')->end()
                                                                    ->integerNode('sparsity')->end()
                                                                    ->integerNode('precision')->end()
                                                                    ->integerNode('trimFactor')->end()
                                                                    ->integerNode('contention')->end()
                                                                ->end()
                                                            ->end()
                                                        ->end()
                                                    ->end()
                                                ->end()
                                            ->end()
                                        ->end()
                                    ->end()
                                    ->arrayNode('extraOptions')
                                        ->children()
                                            ->scalarNode('mongocryptdURI')->end()
                                            ->booleanNode('mongocryptdBypassSpawn')->end()
                                            ->scalarNode('mongocryptdSpawnPath')->end()
                                            ->arrayNode('mongocryptdSpawnArgs')
                                                ->beforeNormalization()
                                                    ->ifString()
                                                    ->then(static fn ($v) => [$v])
                                                ->end()
                                                ->prototype('scalar')->cannotBeEmpty()->end()
                                            ->end()
                                            ->scalarNode('cryptSharedLibPath')->end()
                                            ->booleanNode('cryptSharedLibRequired')->end()
                                        ->end()
                                    ->end()
                                    ->booleanNode('bypassQueryAnalysis')->end()
                                    ->arrayNode('tlsOptions')
                                        ->children()
                                            ->scalarNode('tlsCAFile')->end()
                                            ->scalarNode('tlsCertificateKeyFile')->end()
                                            ->scalarNode('tlsCertificateKeyFilePassword')->end()
                                            ->booleanNode('tlsDisableOCSPEndpointCheck')->end()
                                        ->end()
                                    ->end()
                                ->end()
                                ->validate()
                                    ->always(static function ($v) {
                                        // Remove empty arrays for schemaMap, encryptedFieldsMap, extraOptions, tlsOptions
                                        foreach (
                                            [
                                                'masterKey',
                                                'schemaMap',
                                                'encryptedFieldsMap',
                                                'extraOptions',
                                                'tlsOptions',
                                            ] as $key
                                        ) {
                                            if (! isset($v[$key]) || ! is_array($v[$key]) || count($v[$key]) !== 0) {
                                                continue;
                                            }

                                            unset($v[$key]);
                                        }

                                        return $v;
                                    })
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the "resolve_target_documents" config section.
     */
    private function addResolveTargetDocumentsSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->fixXmlConfig('resolve_target_document')
            ->children()
                ->arrayNode('resolve_target_documents')
                    ->useAttributeAsKey('interface')
                    ->prototype('scalar')
                        ->cannotBeEmpty()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Adds the "types" config section.
     */
    private function addTypesSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->fixXmlConfig('type')
            ->children()
                ->arrayNode('types')
                    ->useAttributeAsKey('name')
                    ->prototype('array')
                        ->beforeNormalization()
                            ->ifString()
                            ->then(static fn ($v) => ['class' => $v])
                        ->end()
                        ->children()
                            ->scalarNode('class')->isRequired()->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }
}
