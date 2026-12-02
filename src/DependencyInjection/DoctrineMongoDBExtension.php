<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\DependencyInjection;

use Composer\InstalledVersions;
use Doctrine\Bundle\MongoDBBundle\Attribute\AsDocumentListener;
use Doctrine\Bundle\MongoDBBundle\Attribute\MapDocument;
use Doctrine\Bundle\MongoDBBundle\DataCollector\ConnectionDiagnostic;
use Doctrine\Bundle\MongoDBBundle\DependencyInjection\Compiler\DocumentAutoDiscoveryPass;
use Doctrine\Bundle\MongoDBBundle\DependencyInjection\Compiler\FixturesCompilerPass;
use Doctrine\Bundle\MongoDBBundle\DependencyInjection\Compiler\ServiceRepositoryCompilerPass;
use Doctrine\Bundle\MongoDBBundle\DependencyInjection\Compiler\TypeProviderPass;
use Doctrine\Bundle\MongoDBBundle\Fixture\ODMFixtureInterface;
use Doctrine\Bundle\MongoDBBundle\Mapping\Driver\DiscoveryAttributeDriver;
use Doctrine\Bundle\MongoDBBundle\Mapping\Driver\XmlDriver;
use Doctrine\Bundle\MongoDBBundle\Repository\ServiceDocumentRepositoryInterface;
use Doctrine\Common\DataFixtures\Loader as DataFixturesLoader;
use Doctrine\Common\EventSubscriber;
use Doctrine\ODM\MongoDB\Configuration as ODMConfiguration;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Mapping\Annotations;
use Doctrine\ODM\MongoDB\Mapping\Attribute;
use Doctrine\ODM\MongoDB\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\Driver\ClassNames;
use Doctrine\Persistence\Mapping\Driver\MappingDriverChain;
use Doctrine\Persistence\Proxy;
use InvalidArgumentException;
use LogicException;
use MongoDB\BSON\Document as BsonDocument;
use MongoDB\Client;
use ProxyManager\Proxy\LazyLoadingInterface;
use ReflectionClass;
use Symfony\Bridge\Doctrine\DependencyInjection\CompilerPass\RegisterEventListenersAndSubscribersPass;
use Symfony\Bridge\Doctrine\Messenger\DoctrineClearEntityManagerWorkerSubscriber;
use Symfony\Bridge\Doctrine\Validator\Constraints\EntityExistsValidator;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\MemcachedAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\FileLoader;
use Symfony\Component\Console\ArgumentResolver\ValueResolver\ValueResolverInterface as ConsoleValueResolverInterface;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureResourceTag;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ExpressionLanguage\CompiledExpressionLanguage;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

use function array_diff_key;
use function array_flip;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_replace;
use function array_values;
use function class_exists;
use function class_implements;
use function count;
use function dirname;
use function glob;
use function implode;
use function in_array;
use function interface_exists;
use function is_array;
use function is_dir;
use function is_string;
use function json_encode;
use function method_exists;
use function realpath;
use function sprintf;
use function str_contains;
use function str_ends_with;

use const GLOB_NOSORT;

/**
 * Doctrine MongoDB ODM extension.
 *
 * @internal Since 5.5. This class must not be used outside the DoctrineMongoDBBundle package.
 */
class DoctrineMongoDBExtension extends Extension
{
    /**
     * Used inside metadata driver method to simplify aggregation of data.
     *
     * @var array<string, array<string, string>> List of driver type => prefix => path
     */
    protected $drivers = [];

    private static ?string $odmVersion = null;

    private static bool|null $odmClassLocatorSupported = null;

    /** @internal */
    public const CONFIGURATION_TAG = 'doctrine.odm.configuration';

    /**
     * @param array<string, mixed> $objectManager A configured object manager
     *
     * @return void
     *
     * @throws InvalidArgumentException
     */
    protected function loadMappingInformation(array $objectManager, ContainerBuilder $container)
    {
        if ($objectManager['auto_mapping']) {
            // automatically register bundle mappings
            foreach (array_keys($container->getParameter('kernel.bundles')) as $bundle) {
                if (! isset($objectManager['mappings'][$bundle])) {
                    $objectManager['mappings'][$bundle] = [
                        'mapping' => true,
                        'is_bundle' => true,
                    ];
                }
            }
        }

        foreach ($objectManager['mappings'] as $mappingName => $mappingConfig) {
            if ($mappingConfig !== null && $mappingConfig['mapping'] === false) {
                continue;
            }

            $mappingConfig = array_replace([
                'dir' => false,
                'type' => false,
                'prefix' => false,
            ], (array) $mappingConfig);

            $mappingConfig['dir'] = $container->getParameterBag()->resolveValue($mappingConfig['dir']);
            // a bundle configuration is detected by realizing that the specified dir is not absolute and existing
            if (! isset($mappingConfig['is_bundle'])) {
                $mappingConfig['is_bundle'] = ! is_dir((string) $mappingConfig['dir']);
            }

            if ($mappingConfig['is_bundle']) {
                $bundle         = null;
                $bundleMetadata = null;
                foreach ($container->getParameter('kernel.bundles') as $name => $class) {
                    if ($mappingName === $name) {
                        $bundle         = new ReflectionClass($class);
                        $bundleMetadata = $container->getParameter('kernel.bundles_metadata')[$name];

                        break;
                    }
                }

                if ($bundle === null) {
                    throw new InvalidArgumentException(sprintf('Bundle "%s" does not exist or it is not enabled.', $mappingName));
                }

                $mappingConfig = $this->getMappingDriverBundleConfigDefaults($mappingConfig, $bundle, $container, $bundleMetadata['path']);
                if (! $mappingConfig) {
                    continue;
                }
            } elseif (! $mappingConfig['type']) {
                 $mappingConfig['type'] = 'attribute';
            }

            $this->assertValidMappingConfiguration($mappingConfig, $objectManager['name']);
            $this->setMappingDriverConfig($mappingConfig, $mappingName);
        }
    }

    /**
     * Register the mapping driver configuration for later use with the object managers metadata driver chain.
     *
     * @param array<string, mixed> $mappingConfig
     *
     * @return void
     *
     * @throws InvalidArgumentException
     */
    protected function setMappingDriverConfig(array $mappingConfig, string $mappingName)
    {
        $mappingDirectory = $mappingConfig['dir'];
        if (! is_dir($mappingDirectory)) {
            throw new InvalidArgumentException(sprintf('Invalid Doctrine mapping path given. Cannot load Doctrine mapping/bundle named "%s".', $mappingName));
        }

        $this->drivers[$mappingConfig['type']][$mappingConfig['prefix']] = realpath($mappingDirectory) ?: $mappingDirectory;
    }

    /**
     * If this is a bundle controlled mapping all the missing information can be autodetected by this method.
     *
     * Returns false when autodetection failed, an array of the completed information otherwise.
     *
     * @param array<string, mixed> $bundleConfig
     *
     * @return array<string, mixed>|false The completed bundle mapping information or false when no mapping information is found
     */
    protected function getMappingDriverBundleConfigDefaults(
        array $bundleConfig,
        ReflectionClass $bundle,
        ContainerBuilder $container,
        ?string $bundleDir = null,
    ): array|false {
        $bundleClassDir = dirname($bundle->getFileName());
        $bundleDir    ??= $bundleClassDir;

        if (! $bundleConfig['type']) {
            $bundleConfig['type'] = $this->detectMetadataDriver($bundleDir, $container);

            if (! $bundleConfig['type'] && $bundleDir !== $bundleClassDir) {
                $bundleConfig['type'] = $this->detectMetadataDriver($bundleClassDir, $container);
            }
        }

        if (! $bundleConfig['type']) {
            // skip this bundle, no mapping information was found.
            return false;
        }

        if (! $bundleConfig['dir']) {
            if (in_array($bundleConfig['type'], ['attribute'])) {
                $bundleConfig['dir'] = $bundleClassDir . '/' . $this->getMappingObjectDefaultName();
            } else {
                $bundleConfig['dir'] = $bundleDir . '/' . $this->getMappingResourceConfigDirectory($bundleDir);
            }
        } else {
            $bundleConfig['dir'] = $bundleDir . '/' . $bundleConfig['dir'];
        }

        if (! $bundleConfig['prefix']) {
            $bundleConfig['prefix'] = $bundle->getNamespaceName() . '\\' . $this->getMappingObjectDefaultName();
        }

        return $bundleConfig;
    }

    /**
     * Register all the collected mapping information with the object manager by registering the appropriate mapping drivers.
     *
     * @param array<string, mixed> $objectManager
     *
     * @return void
     */
    protected function registerMappingDrivers(array $objectManager, ContainerBuilder $container)
    {
        // configure metadata driver for each bundle based on the type of mapping files found
        if ($container->hasDefinition($this->getObjectManagerElementName($objectManager['name'] . '_metadata_driver'))) {
            $chainDriverDef = $container->getDefinition($this->getObjectManagerElementName($objectManager['name'] . '_metadata_driver'));
        } else {
            $chainDriverDef = new Definition($this->getMetadataDriverClass('driver_chain'));
        }

        foreach ($this->drivers as $driverType => $driverPaths) {
            $mappingService = $this->getObjectManagerElementName($objectManager['name'] . '_' . $driverType . '_metadata_driver');
            if ($container->hasDefinition($mappingService)) {
                $mappingDriverDef = $container->getDefinition($mappingService);
                $args             = $mappingDriverDef->getArguments();
                if ($driverType === 'attribute') {
                    $args[1] = array_merge(array_values($driverPaths), $args[1]);
                } else {
                    $args[0] = array_merge(array_values($driverPaths), $args[0]);
                }

                $mappingDriverDef->setArguments($args);
            } else {
                $mappingDriverDef = new Definition($this->getMetadataDriverClass($driverType), [
                    array_values($driverPaths),
                ]);
            }

            if (str_contains($mappingDriverDef->getClass(), 'Xml')) {
                $mappingDriverDef->setArguments([array_flip($driverPaths)]);
                $mappingDriverDef->addMethodCall('setGlobalBasename', ['mapping']);
            }

            $container->setDefinition($mappingService, $mappingDriverDef);

            foreach ($driverPaths as $prefix => $driverPath) {
                $chainDriverDef->addMethodCall('addDriver', [new Reference($mappingService), $prefix]);
            }
        }

        $container->setDefinition($this->getObjectManagerElementName($objectManager['name'] . '_metadata_driver'), $chainDriverDef);
    }

    /**
     * Assertion if the specified mapping information is valid.
     *
     * @param array<string, mixed> $mappingConfig
     *
     * @return void
     *
     * @throws InvalidArgumentException
     */
    protected function assertValidMappingConfiguration(
        array $mappingConfig,
        string $objectManagerName,
    ) {
        if (! $mappingConfig['type'] || ! $mappingConfig['dir'] || ! $mappingConfig['prefix']) {
            throw new InvalidArgumentException(sprintf('Mapping definitions for Doctrine manager "%s" require at least the "type", "dir" and "prefix" options.', $objectManagerName));
        }

        if (! is_dir($mappingConfig['dir'])) {
            throw new InvalidArgumentException(sprintf('Specified non-existing directory "%s" as Doctrine mapping source.', $mappingConfig['dir']));
        }

        if (! in_array($mappingConfig['type'], ['xml', 'attribute'])) {
            throw new InvalidArgumentException(sprintf('Can only configure "xml" or "attribute" through the DoctrineMongoDBBundle. Use your own bundle to configure other metadata drivers. You can register them by adding a new driver to the "%s" service definition.', $this->getObjectManagerElementName($objectManagerName . '_metadata_driver')));
        }
    }

    /**
     * Detects what metadata driver to use for the supplied directory.
     */
    protected function detectMetadataDriver(string $dir, ContainerBuilder $container): ?string
    {
        $configPath = $this->getMappingResourceConfigDirectory($dir);
        $extension  = $this->getMappingResourceExtension();

        if (glob($dir . '/' . $configPath . '/*.' . $extension . '.xml', GLOB_NOSORT)) {
            $driver = 'xml';
        } elseif (glob($dir . '/' . $configPath . '/*.' . $extension . '.php', GLOB_NOSORT)) {
            $driver = 'php';
        } else {
            // add the closest existing directory as a resource
            $resource = $dir . '/' . $configPath;
            while (! is_dir($resource)) {
                $resource = dirname($resource);
            }

            $container->fileExists($resource, false);
            $discoveryPath = $dir . '/' . $this->getMappingObjectDefaultName();
            if ($container->fileExists($discoveryPath, false)) {
                return 'attribute';
            }

            return null;
        }

        $container->fileExists($dir . '/' . $configPath, false);

        return $driver;
    }

    /**
     * Loads a configured object manager metadata, query or result cache driver.
     *
     * @param array<string, mixed> $objectManager
     *
     * @return void
     *
     * @throws InvalidArgumentException in case of unknown driver type.
     */
    protected function loadObjectManagerCacheDriver(
        array $objectManager,
        ContainerBuilder $container,
        string $cacheName,
    ) {
        $this->loadCacheDriver($cacheName, $objectManager['name'], $objectManager[$cacheName . '_driver'], $container);
    }

    /**
     * Returns a modified version of $managerConfigs.
     *
     * The manager called $autoMappedManager will map all bundles that are not mapped by other managers.
     *
     * @param array<string, array<string, mixed>> $managerConfigs
     * @param array<string, string>               $bundles
     *
     * @return array<string, array<string, mixed>>
     */
    protected function fixManagersAutoMappings(array $managerConfigs, array $bundles): array
    {
        $autoMappedManager = $this->validateAutoMapping($managerConfigs);

        if ($autoMappedManager !== null) {
            foreach (array_keys($bundles) as $bundle) {
                foreach ($managerConfigs as $manager) {
                    if (isset($manager['mappings'][$bundle])) {
                        continue 2;
                    }
                }

                $managerConfigs[$autoMappedManager]['mappings'][$bundle] = [
                    'mapping' => true,
                    'is_bundle' => true,
                ];
            }

            $managerConfigs[$autoMappedManager]['auto_mapping'] = false;
        }

        return $managerConfigs;
    }

    /**
     * Search for a manager that is declared as 'auto_mapping' = true.
     *
     * @param array<string, array<string, mixed>> $managerConfigs
     *
     * @throws LogicException
     */
    private function validateAutoMapping(array $managerConfigs): ?string
    {
        $autoMappedManager = null;
        foreach ($managerConfigs as $name => $manager) {
            if (! $manager['auto_mapping']) {
                continue;
            }

            if ($autoMappedManager !== null) {
                throw new LogicException(sprintf('You cannot enable "auto_mapping" on more than one manager at the same time (found in "%s" and "%s"").', $autoMappedManager, $name));
            }

            $autoMappedManager = $name;
        }

        return $autoMappedManager;
    }

    /**
     * Managers with discovery mappings are scoped to their prefixes. Only one
     * manager can discover the classes that no prefix covers, since they would
     * otherwise all receive the same class list.
     *
     * @param array<string, array<string, mixed>> $managerConfigs
     *
     * @throws LogicException
     */
    private function validateAutoDiscoverDocuments(array $managerConfigs, ContainerBuilder $container): void
    {
        if (self::missingDocumentAutoDiscoveryRequirement() !== null) {
            // The requirement error is reported when the option is enabled.
            return;
        }

        $singleDocumentManager = count($managerConfigs) === 1;
        $unscopedManagers      = [];
        foreach ($managerConfigs as $name => $manager) {
            $discoveryPrefixes = $this->separateDiscoveryMappings($name, $manager['mappings'], $container)[0];
            if (! $this->isDocumentAutoDiscoveryEnabled($manager, $name, $discoveryPrefixes, $singleDocumentManager)) {
                continue;
            }

            if ($discoveryPrefixes === []) {
                $unscopedManagers[] = $name;
            }
        }

        if (count($unscopedManagers) > 1) {
            throw new LogicException(sprintf('You cannot enable "auto_discover_documents" on more than one manager at the same time (found in "%s").', implode('", "', $unscopedManagers)));
        }
    }

    /**
     * Responds to the doctrine_mongodb configuration parameter.
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../../config'));

        $configuration = new Configuration();
        $config        = $this->processConfiguration($configuration, $configs);

        $loader->load('mongodb.php');
        $loader->load('cache_warmer.php');
        $loader->load('command.php');
        $loader->load('form.php');
        $loader->load('logger.php');
        $loader->load('profiler.php');
        $loader->load('validator.php');

        // EntityExistsValidator exists since symfony/doctrine-bridge 8.2
        if (! class_exists(EntityExistsValidator::class)) {
            $container->removeDefinition('doctrine_odm.mongodb.validator.exists');
        }

        if (empty($config['default_connection'])) {
            $config['default_connection'] = array_key_first($config['connections']);
        }

        $container->setParameter('doctrine_mongodb.odm.default_connection', $config['default_connection']);

        if (empty($config['default_document_manager'])) {
            $config['default_document_manager'] = array_key_first($config['document_managers']);
        }

        $container->setParameter('doctrine_mongodb.odm.default_document_manager', $config['default_document_manager']);

        TypeProviderPass::registerAutoconfiguration($container);

        $customTypes = $config['types'] ?? [];
        $container->setParameter('doctrine_mongodb.odm.custom_types', $customTypes);

        if ($customTypes !== []) {
            $configuratorDefinition = $container->getDefinition('doctrine_mongodb.odm.manager_configurator.abstract');
            $configuratorDefinition->addMethodCall('loadTypes', [$customTypes]);
        }

        // Disable proxy class generation for PHP 8.4 native lazy objects
        if ($config['enable_native_lazy_objects']) {
            $config['auto_generate_proxy_classes'] = ODMConfiguration::AUTOGENERATE_NEVER;
            $container->removeDefinition('doctrine_mongodb.odm.proxy_cache_warmer');
        }

        // set some options as parameters and unset them
        $config = $this->overrideParameters($config, $container);

        if (class_exists(DataFixturesLoader::class)) {
            // Autowiring fixture loader
            $container->registerForAutoconfiguration(ODMFixtureInterface::class)
                ->addTag(FixturesCompilerPass::FIXTURE_TAG);
        } else {
            $container->removeDefinition('doctrine_mongodb.odm.symfony.fixtures.loader');
            $container->removeDefinition('doctrine_mongodb.odm.command.load_data_fixtures');
        }

        $container->getDefinition('doctrine_mongodb')
            ->setArgument(5, $config['enable_lazy_ghost_objects'] ? Proxy::class : LazyLoadingInterface::class);

        // load the connections
        $this->loadConnections($config['connections'], $container, $config);

        $config['document_managers'] = $this->fixManagersAutoMappings($config['document_managers'], $container->getParameter('kernel.bundles'));

        $this->validateAutoDiscoverDocuments($config['document_managers'], $container);

        // load the document managers
        $this->loadDocumentManagers(
            $config['document_managers'],
            $config['default_document_manager'],
            $config['default_database'],
            $container,
            match (true) {
                $config['enable_native_lazy_objects'] => 'setUseNativeLazyObject',
                $config['enable_lazy_ghost_objects'] => 'setUseLazyGhostObject',
                default => null,
            },
            $config['connections'],
        );

        if ($config['resolve_target_documents']) {
            $def = $container->findDefinition('doctrine_mongodb.odm.listeners.resolve_target_document');
            foreach ($config['resolve_target_documents'] as $name => $implementation) {
                $def->addMethodCall('addResolveTargetDocument', [$name, $implementation, []]);
            }

            // Register service has an event subscriber if implement interface
            if (in_array(EventSubscriber::class, class_implements($container->getParameterBag()->resolveValue($def->getClass())))) {
                $def->addTag('doctrine_mongodb.odm.event_subscriber');
            } else {
                $def->addTag('doctrine_mongodb.odm.event_listener', ['event' => 'loadClassMetadata']);
            }
        }

        $container->registerForAutoconfiguration(ServiceDocumentRepositoryInterface::class)
            ->addTag(ServiceRepositoryCompilerPass::REPOSITORY_SERVICE_TAG);

        // symfony/doctrine-bridge 8.2 added the "before" and "after" options of the event listener tag,
        // which RegisterEventListenersAndSubscribersPass reads and orders with sortByConstraints()
        $bridgeOrdersListeners = method_exists(RegisterEventListenersAndSubscribersPass::class, 'sortByConstraints');

        /** @phpstan-ignore argument.type (Needed for the $reflector parameter) */
        $container->registerAttributeForAutoconfiguration(AsDocumentListener::class, static function (ChildDefinition $definition, AsDocumentListener $attribute, ReflectionClass $reflector) use ($bridgeOrdersListeners): void {
            if (! $bridgeOrdersListeners && ($attribute->before !== null || $attribute->after !== null)) {
                throw new LogicException(sprintf('Using "before" or "after" in #[AsDocumentListener] on "%s" requires symfony/doctrine-bridge 8.2 or higher.', $reflector->getName()));
            }

            $definition->addTag('doctrine_mongodb.odm.event_listener', [
                'event'      => $attribute->event,
                'connection' => $attribute->connection,
                'priority'   => $attribute->priority,
                'before'     => $attribute->before,
                'after'      => $attribute->after,
            ]);
        });

        $canDiscoverDocuments = self::missingDocumentAutoDiscoveryRequirement() === null;

        // Document classes are excluded from the container by default
        foreach (
            [
                // Deprecated since ODM 2.16
                Annotations\Document::class,
                Annotations\EmbeddedDocument::class,
                Annotations\MappedSuperclass::class,
                Annotations\View::class,
                Annotations\QueryResultDocument::class,
                Annotations\File::class,
                // New in ODM 2.16
                Attribute\Document::class,
                Attribute\EmbeddedDocument::class,
                Attribute\MappedSuperclass::class,
                Attribute\View::class,
                Attribute\QueryResultDocument::class,
                Attribute\File::class,
            ] as $class
        ) {
            if (class_exists($class)) {
                $container->registerAttributeForAutoconfiguration($class, static function (ChildDefinition $definition, object $attribute) use ($canDiscoverDocuments): void {
                    $definition->addTag('container.excluded', ['source' => sprintf('with #[%s] attribute', $attribute::class)]);

                    if ($canDiscoverDocuments) {
                        // addTag() rather than addResourceTag(): "container.excluded"
                        // is already added above with a more precise source, and
                        // addResourceTag() would add it a second time.
                        $definition->addTag(DocumentAutoDiscoveryPass::DOCUMENT_TAG);
                    }
                });
            }
        }

        $this->loadMessengerServices($container, $loader);

        $this->loadEntityValueResolverServices($container, $loader, $config);
    }

    /**
     * Uses some of the extension options to override DI extension parameters.
     *
     * @param array            $options   The available configuration options
     * @param ContainerBuilder $container A ContainerBuilder instance
     *
     * @return array<string, mixed>
     */
    protected function overrideParameters(array $options, ContainerBuilder $container): array
    {
        $overrides = [
            'proxy_namespace',
            'proxy_dir',
            'auto_generate_proxy_classes',
            'hydrator_namespace',
            'hydrator_dir',
            'auto_generate_hydrator_classes',
            'default_commit_options',
            'persistent_collection_dir',
            'persistent_collection_namespace',
            'auto_generate_persistent_collection_classes',
        ];

        foreach ($overrides as $key) {
            if (isset($options[$key])) {
                $container->setParameter('doctrine_mongodb.odm.' . $key, $options[$key]);

                // the option should not be used, the parameter should be referenced
                unset($options[$key]);
            }
        }

        return $options;
    }

    /**
     * Loads the document managers configuration.
     *
     * @param array                $dmConfigs   An array of document manager configs
     * @param string|null          $defaultDM   The default document manager name
     * @param string               $defaultDB   The default db name
     * @param ContainerBuilder     $container   A ContainerBuilder instance
     * @param array<string, mixed> $connections Configuration of connections
     */
    protected function loadDocumentManagers(array $dmConfigs, string|null $defaultDM, string $defaultDB, ContainerBuilder $container, ?string $lazyObjectSetter = null, array $connections = []): void
    {
        $singleDocumentManager = count($dmConfigs) === 1;

        $dms             = [];
        $metadataDrivers = [];
        foreach ($dmConfigs as $name => $documentManager) {
            $documentManager['name']                           = $name;
            [$discoveryPrefixes, $documentManager['mappings']] = $this->separateDiscoveryMappings($name, $documentManager['mappings'], $container);

            $this->loadDocumentManager(
                $documentManager,
                $defaultDM,
                $defaultDB,
                $container,
                $lazyObjectSetter,
                $connections,
            );

            if ($this->isDocumentAutoDiscoveryEnabled($documentManager, $name, $discoveryPrefixes, $singleDocumentManager)) {
                $this->registerDocumentAutoDiscoveryDriver($documentManager, $container, $discoveryPrefixes);
            }

            $dms[$name]             = sprintf('doctrine_mongodb.odm.%s_document_manager', $name);
            $metadataDrivers[$name] = new Reference(sprintf('doctrine_mongodb.odm.%s_metadata_driver', $name));
        }

        $container->setParameter('doctrine_mongodb.odm.document_managers', $dms);

        $container->getDefinition('doctrine_mongodb')->replaceArgument(7, new ServiceLocatorArgument($metadataDrivers));
    }

    /**
     * Loads a document manager configuration.
     *
     * @param array                $documentManager A document manager configuration array
     * @param string|null          $defaultDM       The default document manager name
     * @param string               $defaultDB       The default db name
     * @param ContainerBuilder     $container       A ContainerBuilder instance
     * @param array<string, mixed> $connections     Configuration of connections
     */
    protected function loadDocumentManager(array $documentManager, string|null $defaultDM, string $defaultDB, ContainerBuilder $container, ?string $lazyObjectSetter = null, array $connections = []): void
    {
        $connectionName  = $documentManager['connection'] ?? $documentManager['name'];
        $configurationId = sprintf('doctrine_mongodb.odm.%s_configuration', $documentManager['name']);
        $defaultDatabase = $documentManager['database'] ?? $defaultDB;

        $odmConfigDef = new Definition(ODMConfiguration::class);
        $odmConfigDef->addTag(self::CONFIGURATION_TAG);
        $container->setDefinition(
            $configurationId,
            $odmConfigDef,
        );

        $this->loadDocumentManagerBundlesMappingInformation($documentManager, $odmConfigDef, $container);
        $this->loadObjectManagerCacheDriver($documentManager, $container, 'metadata_cache');

        $methods = [
            'setMetadataCache' => new Reference(sprintf('doctrine_mongodb.odm.%s_metadata_cache', $documentManager['name'])),
            'setMetadataDriverImpl' => new Reference(sprintf('doctrine_mongodb.odm.%s_metadata_driver', $documentManager['name'])),
            'setProxyDir' => '%doctrine_mongodb.odm.proxy_dir%',
            'setProxyNamespace' => '%doctrine_mongodb.odm.proxy_namespace%',
            'setAutoGenerateProxyClasses' => '%doctrine_mongodb.odm.auto_generate_proxy_classes%',
            'setHydratorDir' => '%doctrine_mongodb.odm.hydrator_dir%',
            'setHydratorNamespace' => '%doctrine_mongodb.odm.hydrator_namespace%',
            'setAutoGenerateHydratorClasses' => '%doctrine_mongodb.odm.auto_generate_hydrator_classes%',
            'setDefaultDB' => $defaultDatabase,
            'setDefaultCommitOptions' => '%doctrine_mongodb.odm.default_commit_options%',
            'setDefaultDocumentRepositoryClassName' => $documentManager['default_document_repository_class'],
            'setDefaultGridFSRepositoryClassName' => $documentManager['default_gridfs_repository_class'],
            'setPersistentCollectionDir' => '%doctrine_mongodb.odm.persistent_collection_dir%',
            'setPersistentCollectionNamespace' => '%doctrine_mongodb.odm.persistent_collection_namespace%',
            'setAutoGeneratePersistentCollectionClasses' => '%doctrine_mongodb.odm.auto_generate_persistent_collection_classes%',
        ];

        if (isset($connections[$connectionName]['autoEncryption'])) {
            if (! method_exists(ODMConfiguration::class, 'setAutoEncryption')) {
                throw new InvalidArgumentException(sprintf('The "autoEncryption" option requires doctrine/mongodb-odm version 2.12 or higher, "%s" installed.', self::getODMVersion()));
            }

            $autoEncryption                 = $connections[$connectionName]['autoEncryption'];
            $methods['setAutoEncryption']   = array_diff_key(
                $this->normalizeAutoEncryption($autoEncryption, $defaultDB),
                ['kmsProviders' => false],
            );
            $methods['setKmsProvider']      = $autoEncryption['kmsProvider'];
            $methods['setDefaultMasterKey'] = $autoEncryption['masterKey'] ?? null;
        }

        if ($lazyObjectSetter) {
            $methods[$lazyObjectSetter] = true;
        }

        if (method_exists(ODMConfiguration::class, 'setUseTransactionalFlush')) {
            $methods['setUseTransactionalFlush'] = $documentManager['use_transactional_flush'];
        }

        if ($documentManager['repository_factory']) {
            $methods['setRepositoryFactory'] = new Reference($documentManager['repository_factory']);
        }

        if ($documentManager['persistent_collection_factory']) {
            $methods['setPersistentCollectionFactory'] = new Reference($documentManager['persistent_collection_factory']);
        }

        // logging
        if ($container->getParameterBag()->resolveValue($documentManager['logging'])) {
            $container->getDefinition('doctrine_mongodb.odm.psr_command_logger')
                ->addTag('doctrine_mongodb.odm.command_logger');
        }

        // profiler
        if ($container->getParameterBag()->resolveValue($documentManager['profiler']['enabled'])) {
            $container->getDefinition('doctrine_mongodb.odm.data_collector.command_logger')
                ->addTag('doctrine_mongodb.odm.command_logger');

            $container->getDefinition('doctrine_mongodb.odm.stopwatch_command_logger')
                ->addTag('doctrine_mongodb.odm.command_logger');

            $container
                ->getDefinition('doctrine_mongodb.odm.data_collector')
                ->addTag('data_collector', ['id' => 'mongodb', 'template' => '@DoctrineMongoDB/Collector/mongodb.html.twig']);
        }

        $enabledFilters = [];
        foreach ($documentManager['filters'] as $name => $filter) {
            $parameters = $filter['parameters'] ?? [];
            $odmConfigDef->addMethodCall('addFilter', [$name, $filter['class'], $parameters]);
            if ($filter['enabled']) {
                $enabledFilters[] = $name;
            }
        }

        $managerConfiguratorName = sprintf('doctrine_mongodb.odm.%s_manager_configurator', $documentManager['name']);

        $container
            ->setDefinition(
                $managerConfiguratorName,
                new ChildDefinition('doctrine_mongodb.odm.manager_configurator.abstract'),
            )
            ->replaceArgument(0, $enabledFilters);

        foreach ($methods as $method => $arg) {
            if ($odmConfigDef->hasMethodCall($method)) {
                $odmConfigDef->removeMethodCall($method);
            }

            $odmConfigDef->addMethodCall($method, [$arg]);
        }

        $odmDmArgs = [
            new Reference(sprintf('doctrine_mongodb.odm.%s_connection', $connectionName)),
            new Reference($configurationId),
            // Document managers will share their connection's event manager
            new Reference(sprintf('doctrine_mongodb.odm.%s_connection.event_manager', $connectionName)),
        ];
        $odmDmDef  = new ChildDefinition('doctrine_mongodb.odm.document_manager.abstract');
        $odmDmDef->setArguments($odmDmArgs);
        $odmDmDef->addTag('doctrine_mongodb.odm.document_manager');

        $container
            ->setDefinition(sprintf('doctrine_mongodb.odm.%s_document_manager', $documentManager['name']), $odmDmDef)
            ->setConfigurator([new Reference($managerConfiguratorName), 'configure']);

        if ($documentManager['name'] !== $defaultDM) {
            return;
        }

        $container->setAlias(
            'doctrine_mongodb.odm.document_manager',
            new Alias(sprintf('doctrine_mongodb.odm.%s_document_manager', $documentManager['name'])),
        );
        $container->getAlias('doctrine_mongodb.odm.document_manager')->setPublic(true);

        $container->setAlias(
            'doctrine_mongodb.odm.event_manager',
            new Alias(sprintf('doctrine_mongodb.odm.%s_connection.event_manager', $connectionName)),
        );
    }

    /**
     * Loads the configured connections.
     *
     * @param array<string, array<string, mixed>> $connections An array of connections configurations
     * @param ContainerBuilder                    $container   A ContainerBuilder instance
     * @param array<string, mixed>                $config      An array of connections configurations
     */
    protected function loadConnections(
        array $connections,
        ContainerBuilder $container,
        array $config,
    ): void {
        $cons = [];
        foreach ($connections as $name => $connection) {
            // Define an event manager for this connection
            $eventManagerId = sprintf('doctrine_mongodb.odm.%s_connection.event_manager', $name);
            $container->setDefinition(
                $eventManagerId,
                new ChildDefinition('doctrine_mongodb.odm.connection.event_manager'),
            );

            $configurationId = sprintf('doctrine_mongodb.odm.%s_configuration', $name);
            $container->setDefinition(
                $configurationId,
                new Definition(ODMConfiguration::class),
            );

            $driverOptions = $this->normalizeDriverOptions($connection, $config);
            $odmConnArgs   = [
                $connection['server'] ?? null,
                /* phpcs:ignore Squiz.Arrays.ArrayDeclaration.ValueNoNewline */
                $connection['options'] ?? [],
                $driverOptions,
            ];

            $odmConnDef = new Definition(Client::class, $odmConnArgs);
            $odmConnDef->setPublic(true);
            $id = sprintf('doctrine_mongodb.odm.%s_connection', $name);
            $container->setDefinition($id, $odmConnDef);
            $cons[$name] = $id;

            // Diagnostic service
            $container->register(sprintf('doctrine_mongodb.odm.%s_connection_diagnostic', $name), ConnectionDiagnostic::class)
                ->setArguments([new Reference($id), $driverOptions])
                ->addTag('doctrine_mongodb.connection_diagnostic', ['name' => $name]);
        }

        $container->setParameter('doctrine_mongodb.odm.connections', $cons);
    }

    private function loadMessengerServices(ContainerBuilder $container, FileLoader $loader): void
    {
        if (! interface_exists(MessageBusInterface::class) || ! class_exists(DoctrineClearEntityManagerWorkerSubscriber::class)) {
            return;
        }

        $loader->load('messenger.php');
    }

    /** @param array<string, mixed> $config */
    private function loadEntityValueResolverServices(ContainerBuilder $container, FileLoader $loader, array $config): void
    {
        $loader->load('value_resolver.php');

        if (! class_exists(ExpressionLanguage::class)) {
            $container->removeDefinition('doctrine_mongodb.odm.document_value_resolver.expression_language');
        } elseif (class_exists(CompiledExpressionLanguage::class)) {
            // CompiledExpressionLanguage exists since symfony/expression-language 8.2
            $container->getDefinition('doctrine_mongodb.odm.document_value_resolver.expression_language')
                ->addTag('expression_language.compiled', ['string_expressions' => [MapDocument::class => ['expr']]]);
        }

        // The Console ValueResolverInterface is available in Symfony 8.1 and higher
        if (! interface_exists(ConsoleValueResolverInterface::class)) {
            $container->removeDefinition('doctrine_mongodb.odm.document_value_resolver.console');
        }

        $controllerResolverDefaults = [];

        if (! $config['controller_resolver']['enabled']) {
            $controllerResolverDefaults['disabled'] = true;
        }

        if (! $config['controller_resolver']['auto_mapping']) {
            $controllerResolverDefaults['mapping'] = [];
        }

        if ($controllerResolverDefaults === []) {
            return;
        }

        $container->getDefinition('doctrine_mongodb.odm.document_value_resolver')->setArgument(2, (new Definition(MapDocument::class))->setArguments([
            null,
            null,
            null,
            $controllerResolverDefaults['mapping'] ?? null,
            null,
            null,
            null,
            $controllerResolverDefaults['disabled'] ?? false,
        ]));

        if ($container->hasDefinition('doctrine_mongodb.odm.document_value_resolver.console')) {
            $container->getDefinition('doctrine_mongodb.odm.document_value_resolver.console')->setArgument(2, (new Definition(MapDocument::class))->setArguments([
                null,
                null,
                null,
                $controllerResolverDefaults['mapping'] ?? null,
                null,
                null,
                null,
                $controllerResolverDefaults['disabled'] ?? false,
            ]));
        }
    }

    /**
     * Normalizes the driver options array
     *
     * @param array<string, mixed> $connection Connection configuration
     * @param array<string, mixed> $config     Full configuration
     *
     * @return array<string, mixed>
     */
    private function normalizeDriverOptions(array $connection, array $config): array
    {
        $driverOptions            = $connection['driver_options'] ?? [];
        $driverOptions['typeMap'] = DocumentManager::CLIENT_TYPEMAP;

        if (isset($driverOptions['context'])) {
            $driverOptions['context'] = new Reference($driverOptions['context']);
        }

        if (isset($connection['autoEncryption'])) {
            $driverOptions['autoEncryption'] = $this->normalizeAutoEncryption($connection['autoEncryption'], $config['default_database']);
        }

        $driverOptions['driver'] = [
            'name' => 'symfony-mongodb',
            'version' => self::getODMVersion(),
        ];

        return $driverOptions;
    }

    /**
     * Prepare the auto encryption configuration for the connection.
     *
     * @param array<string, mixed> $autoEncryption The AutoEncryption configuration of a connection
     * @param string               $defaultDB      The default database name
     *
     * @return array<string, mixed>
     */
    private function normalizeAutoEncryption(array $autoEncryption, string $defaultDB): array
    {
        if (! isset($autoEncryption['kmsProvider']['type'])) {
            throw new InvalidArgumentException('The "kmsProvider" option must contain a "type" key.');
        }

        $provider     = $autoEncryption['kmsProvider']['type'];
        $providerOpts = array_diff_key($autoEncryption['kmsProvider'], ['type' => true]);
        // To use "Automatic Credentials", the provider options must be an empty document.
        // Fix the empty array to an empty stdClass object, as the driver expects it.
        if ($providerOpts === []) {
            $providerOpts = new Definition('stdClass');
        }

        $autoEncryption['kmsProviders'] = [$provider => $providerOpts];

        if (isset($autoEncryption['tlsOptions'])) {
            $autoEncryption['tlsOptions'] = [$provider => $autoEncryption['tlsOptions']];
        }

        unset($autoEncryption['kmsProvider']);
        unset($autoEncryption['masterKey']);

        if (isset($autoEncryption['keyVaultClient'])) {
            $autoEncryption['keyVaultClient'] = new Reference($autoEncryption['keyVaultClient']);
        }

        $autoEncryption['keyVaultNamespace'] ??= $defaultDB . '.datakeys';

        if (isset($autoEncryption['encryptedFieldsMap'])) {
            foreach ($autoEncryption['encryptedFieldsMap'] as &$value) {
                // Wrap the encrypted fields in a 'fields' key as required the encryptedFieldsMap structure.
                // Some values can be BSON binary, date or numbers, the extended JSON format is used to convert them BSON document.
                $value = (new Definition(BsonDocument::class))->setFactory([BsonDocument::class, 'fromJSON'])->setArguments([json_encode($value)]);
            }
        }

        return $autoEncryption;
    }

    /**
     * Loads an ODM document managers bundle mapping information.
     *
     * There are two distinct configuration possibilities for mapping information:
     *
     * 1. Specify a bundle and optionally details where the entity and mapping information reside.
     * 2. Specify an arbitrary mapping location.
     *
     * @param array            $documentManager A configured ODM entity manager.
     * @param Definition       $odmConfigDef    A Definition instance
     * @param ContainerBuilder $container       A ContainerBuilder instance
     *
     * @example
     *
     *  doctrine_mongodb:
     *     mappings:
     *         App1: ~
     *         App2: xml
     *         App3: { type: attribute }
     *         App4: { type: xml, dir: config/doctrine/mapping }
     *         App5:
     *             type: xml
     *             dir: [app-mappings1/, app-mappings2/]
     *             alias: AppAlias
     *         arbitrary_key:
     *             type: xml
     *             dir: %kernel.dir%/../src/vendor/DoctrineExtensions/lib/DoctrineExtensions/Documents
     *             prefix: DoctrineExtensions\Documents\
     *             alias: DExt
     *
     * In the case of bundles everything is really optional (which leads to autodetection for this bundle) but
     * in the mappings key everything except alias is a required argument.
     */
    protected function loadDocumentManagerBundlesMappingInformation(array $documentManager, Definition $odmConfigDef, ContainerBuilder $container): void
    {
        // reset the state of drivers. They are only used by this method and children.
        $this->drivers = [];

        $this->loadMappingInformation($documentManager, $container);
        $this->registerMappingDrivers($documentManager, $container);
    }

    /**
     * @param array<string, mixed> $documentManager
     * @param list<string>         $discoveryPrefixes
     */
    private function isDocumentAutoDiscoveryEnabled(
        array $documentManager,
        string $managerName,
        array $discoveryPrefixes,
        bool $singleDocumentManager,
    ): bool {
        $autoDiscover = $documentManager['auto_discover_documents'];

        if ($autoDiscover === false) {
            if ($discoveryPrefixes !== []) {
                throw new InvalidArgumentException(sprintf('The discovery mappings of the "%s" document manager require "auto_discover_documents" to be enabled.', $managerName));
            }

            return false;
        }

        if ($autoDiscover === true || $discoveryPrefixes !== []) {
            return true;
        }

        return $singleDocumentManager
            && $documentManager['mappings'] === []
            && ! $documentManager['auto_mapping']
            && self::missingDocumentAutoDiscoveryRequirement() === null;
    }

    /**
     * A mapping without "dir" is a discovery mapping: its key or "prefix" option
     * declares a namespace whose documents are discovered by the manager.
     *
     * @param array<string, mixed> $mappings
     *
     * @return array{list<string>, array<string, mixed>} The discovery prefixes and the remaining mappings.
     */
    private function separateDiscoveryMappings(string $managerName, array $mappings, ContainerBuilder $container): array
    {
        $bundles     = $container->getParameter('kernel.bundles');
        $bundleNames = is_array($bundles)
            ? array_map(static fn (mixed $name): string => (string) $name, array_keys($bundles))
            : [];

        $prefixes = [];
        foreach ($mappings as $name => $mappingConfig) {
            $mapping = (array) $mappingConfig;

            if (($mapping['mapping'] ?? true) === false) {
                continue;
            }

            $dir = $mapping['dir'] ?? false;
            if (is_string($dir) && $dir !== '') {
                continue;
            }

            if (($mapping['is_bundle'] ?? null) === true) {
                continue;
            }

            $mappingName = (string) $name;
            $prefix      = $mapping['prefix'] ?? false;
            if (! is_string($prefix) || $prefix === '') {
                if (! str_contains($mappingName, '\\')) {
                    continue;
                }

                if (! str_ends_with($mappingName, '\\')) {
                    throw new InvalidArgumentException(sprintf('The discovery mapping "%s" of the "%s" document manager must end with a backslash.', $mappingName, $managerName));
                }

                $prefix = $mappingName;
            } elseif (in_array($mappingName, $bundleNames, true)) {
                continue;
            } elseif (! str_ends_with($prefix, '\\')) {
                throw new InvalidArgumentException(sprintf('The discovery mapping "%s" of the "%s" document manager must end with a backslash.', $mappingName, $managerName));
            }

            $type = $mapping['type'] ?? false;
            if ($type !== false && $type !== 'attribute') {
                throw new InvalidArgumentException(sprintf('The discovery mapping "%s" of the "%s" document manager must use the "attribute" type.', $mappingName, $managerName));
            }

            $prefix = $container->getParameterBag()->resolveValue($prefix);
            if (! is_string($prefix) || $prefix === '') {
                continue;
            }

            $prefixes[] = $prefix;
            unset($mappings[$name]);
        }

        return [$prefixes, $mappings];
    }

    /**
     * @param array<string, mixed> $documentManager   A configured document manager
     * @param list<string>         $discoveryPrefixes The prefixes declared by the discovery mappings
     */
    private function registerDocumentAutoDiscoveryDriver(array $documentManager, ContainerBuilder $container, array $discoveryPrefixes): void
    {
        $missingRequirement = self::missingDocumentAutoDiscoveryRequirement();
        if ($missingRequirement !== null) {
            throw new LogicException(sprintf('The "auto_discover_documents" option requires %s.', $missingRequirement));
        }

        $locatorId  = $this->getObjectManagerElementName($documentManager['name'] . '_auto_discover_class_locator');
        $driverId   = $this->getObjectManagerElementName($documentManager['name'] . '_auto_discover_metadata_driver');
        $locatorDef = new Definition(ClassNames::class, [[]]);
        $locatorDef->addTag(DocumentAutoDiscoveryPass::LOCATOR_TAG, [
            'document_manager' => $documentManager['name'],
            'driver' => $driverId,
            'prefixes' => $discoveryPrefixes,
        ]);
        $container->setDefinition($locatorId, $locatorDef);

        $container->setDefinition($driverId, new Definition(DiscoveryAttributeDriver::class, [new Reference($locatorId), [], $discoveryPrefixes]));

        $container->getDefinition($this->getObjectManagerElementName($documentManager['name'] . '_metadata_driver'))
            ->addMethodCall('setDefaultDriver', [new Reference($driverId)]);
    }

    private static function missingDocumentAutoDiscoveryRequirement(): string|null
    {
        if (! class_exists(ClassNames::class)) {
            return 'doctrine/persistence 4.1 (Doctrine\Persistence\Mapping\Driver\ClassNames)';
        }

        // Resource tags were added in symfony/dependency-injection 7.3, and the
        // attributes of abstract resource classes are read since 7.4. The latter
        // is needed to discover mapped superclasses.
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (! method_exists(ContainerBuilder::class, 'findTaggedResourceIds') || ! class_exists(AutoconfigureResourceTag::class)) {
            return 'symfony/dependency-injection 7.4 (resource tags on abstract classes)';
        }

        if (! self::isOdmClassLocatorSupported()) {
            return 'doctrine/mongodb-odm 2.12 (AttributeDriver accepting a ClassLocator)';
        }

        return null;
    }

    private static function isOdmClassLocatorSupported(): bool
    {
        // Older ODM versions cast the locator to an array of paths instead of using it.
        return self::$odmClassLocatorSupported ??= (new AttributeDriver(new ClassNames([])))->getPaths() === [];
    }

    protected function getObjectManagerElementName(string $name): string
    {
        return 'doctrine_mongodb.odm.' . $name;
    }

    protected function getMappingObjectDefaultName(): string
    {
        return 'Document';
    }

    protected function getMappingResourceConfigDirectory(?string $bundleDir = null): string
    {
        if ($bundleDir !== null && is_dir($bundleDir . '/config/doctrine')) {
            return 'config/doctrine';
        }

        return 'Resources/config/doctrine';
    }

    protected function getMappingResourceExtension(): string
    {
        return 'mongodb';
    }

    protected function getMetadataDriverClass(string $driverType): string
    {
        return match ($driverType) {
            'driver_chain' => MappingDriverChain::class,
            'attribute' => AttributeDriver::class,
            'xml' => XmlDriver::class,
            default => throw new InvalidArgumentException(sprintf('Metadata driver not supported: "%s"', $driverType))
        };
    }

    public function getAlias(): string
    {
        return 'doctrine_mongodb';
    }

    /**
     * Returns the namespace to be used for this extension (XML namespace).
     *
     * @return string The XML namespace
     */
    public function getNamespace(): string
    {
        return 'http://symfony.com/schema/dic/doctrine/odm/mongodb';
    }

    public function getXsdValidationBasePath(): string
    {
        return __DIR__ . '/../../config/schema';
    }

    /**
     * Loads a cache driver.
     *
     * @param array<string, mixed> $cacheDriver
     *
     * @throws InvalidArgumentException
     */
    protected function loadCacheDriver(
        string $cacheName,
        string $objectManagerName,
        array $cacheDriver,
        ContainerBuilder $container,
    ): string {
        if (isset($cacheDriver['namespace'])) {
            $cacheDriverServiceId = $this->getObjectManagerElementName($objectManagerName . '_' . $cacheName);

            switch ($cacheDriver['type']) {
                case 'service':
                    $container->setAlias($cacheDriverServiceId, new Alias($cacheDriver['id'], false));

                    return $cacheDriverServiceId;

                case 'memcached':
                    $memcachedClass         = ! empty($cacheDriver['class']) ? $cacheDriver['class'] : '%' . $this->getObjectManagerElementName('cache.memcached.class') . '%';
                    $memcachedInstanceClass = ! empty($cacheDriver['instance_class']) ? $cacheDriver['instance_class'] : '%' . $this->getObjectManagerElementName('cache.memcached_instance.class') . '%';
                    $memcachedHost          = ! empty($cacheDriver['host']) ? $cacheDriver['host'] : '%' . $this->getObjectManagerElementName('cache.memcached_host') . '%';
                    $memcachedPort          = ! empty($cacheDriver['port']) ? $cacheDriver['port'] : '%' . $this->getObjectManagerElementName('cache.memcached_port') . '%';
                    $cacheDef               = new Definition($memcachedClass);
                    $memcachedInstance      = new Definition($memcachedInstanceClass);
                    $memcachedInstance->addMethodCall('addServer', [
                        $memcachedHost,
                        $memcachedPort,
                    ]);
                    $container->setDefinition($this->getObjectManagerElementName(sprintf('%s_memcached_instance', $objectManagerName)), $memcachedInstance);
                    $cacheDef->addMethodCall('setMemcached', [new Reference($this->getObjectManagerElementName(sprintf('%s_memcached_instance', $objectManagerName)))]);
                    break;
                case 'redis':
                case 'valkey':
                    $redisClass         = ! empty($cacheDriver['class']) ? $cacheDriver['class'] : '%' . $this->getObjectManagerElementName('cache.redis.class') . '%';
                    $redisInstanceClass = ! empty($cacheDriver['instance_class']) ? $cacheDriver['instance_class'] : '%' . $this->getObjectManagerElementName('cache.redis_instance.class') . '%';
                    $redisHost          = ! empty($cacheDriver['host']) ? $cacheDriver['host'] : '%' . $this->getObjectManagerElementName('cache.redis_host') . '%';
                    $redisPort          = ! empty($cacheDriver['port']) ? $cacheDriver['port'] : '%' . $this->getObjectManagerElementName('cache.redis_port') . '%';
                    $cacheDef           = new Definition($redisClass);
                    $redisInstance      = new Definition($redisInstanceClass);
                    $redisInstance->addMethodCall('connect', [
                        $redisHost,
                        $redisPort,
                    ]);
                    $container->setDefinition($this->getObjectManagerElementName(sprintf('%s_redis_instance', $objectManagerName)), $redisInstance);
                    $cacheDef->addMethodCall('setRedis', [new Reference($this->getObjectManagerElementName(sprintf('%s_redis_instance', $objectManagerName)))]);
                    break;
                case 'apc':
                case 'apcu':
                case 'array':
                case 'xcache':
                case 'wincache':
                case 'zenddata':
                    $cacheDef = new Definition('%' . $this->getObjectManagerElementName(sprintf('cache.%s.class', $cacheDriver['type'])) . '%');
                    break;
                default:
                    throw new InvalidArgumentException(sprintf('"%s" is an unrecognized Doctrine cache driver.', $cacheDriver['type']));
            }

            if (! isset($cacheDriver['namespace'])) {
                // generate a unique namespace for the given application
                if ($container->hasParameter('cache.prefix.seed')) {
                    $seed = $container->getParameterBag()->resolveValue($container->getParameter('cache.prefix.seed'));
                } else {
                    $seed  = '_' . $container->getParameter('kernel.project_dir');
                    $seed .= '.' . $container->getParameter('kernel.container_class');
                }

                $namespace = 'sf_' . $this->getMappingResourceExtension() . '_' . $objectManagerName . '_' . ContainerBuilder::hash($seed);

                $cacheDriver['namespace'] = $namespace;
            }

            $cacheDef->addMethodCall('setNamespace', [$cacheDriver['namespace']]);

            $container->setDefinition($cacheDriverServiceId, $cacheDef);

            return $cacheDriverServiceId;
        }

        $cacheDriverServiceId = $this->getObjectManagerElementName($objectManagerName . '_' . $cacheName);

        switch ($cacheDriver['type']) {
            case 'service':
                $container->setAlias($cacheDriverServiceId, new Alias($cacheDriver['id'], false));

                return $cacheDriverServiceId;

            case 'memcached':
                $memcachedClass         = $cacheDriver['class'] ?? MemcachedAdapter::class;
                $memcachedInstanceClass = $cacheDriver['instance_class'] ?? 'Memcached';
                $memcachedHost          = $cacheDriver['host'] ?? 'localhost';
                $memcachedPort          = $cacheDriver['port'] ?? '11211';
                $memcachedInstance      = new Definition($memcachedInstanceClass);
                $memcachedInstance->addMethodCall('addServer', [
                    $memcachedHost,
                    $memcachedPort,
                ]);
                $container->setDefinition($this->getObjectManagerElementName(sprintf('%s_memcached_instance', $objectManagerName)), $memcachedInstance);

                $cacheDef = new Definition($memcachedClass, [new Reference($this->getObjectManagerElementName(sprintf('%s_memcached_instance', $objectManagerName)))]);

                break;

            case 'redis':
                $redisClass         = $cacheDriver['class'] ?? RedisAdapter::class;
                $redisInstanceClass = $cacheDriver['instance_class'] ?? 'Redis';
                $redisHost          = $cacheDriver['host'] ?? 'localhost';
                $redisPort          = $cacheDriver['port'] ?? '6379';
                $redisInstance      = new Definition($redisInstanceClass);
                $redisInstance->addMethodCall('connect', [
                    $redisHost,
                    $redisPort,
                ]);
                $container->setDefinition($this->getObjectManagerElementName(sprintf('%s_redis_instance', $objectManagerName)), $redisInstance);

                $cacheDef = new Definition($redisClass, [new Reference($this->getObjectManagerElementName(sprintf('%s_redis_instance', $objectManagerName)))]);

                break;

            case 'apcu':
                $cacheDef = new Definition(ApcuAdapter::class);

                break;

            case 'array':
                $cacheDef = new Definition(ArrayAdapter::class);

                break;

            default:
                throw new InvalidArgumentException(sprintf('"%s" is an unrecognized cache driver.', $cacheDriver['type']));
        }

        $cacheDef->setPublic(false);
        $container->setDefinition($cacheDriverServiceId, $cacheDef);

        return $cacheDriverServiceId;
    }

    private static function getODMVersion(): string
    {
        if (self::$odmVersion === null) {
            try {
                self::$odmVersion = InstalledVersions::getPrettyVersion('doctrine/mongodb-odm') ?? 'no version';
            } catch (Throwable) {
                return 'unknown';
            }
        }

        return self::$odmVersion;
    }
}
