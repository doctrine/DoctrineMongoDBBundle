<?php

declare(strict_types=1);

namespace Doctrine\Bundle\MongoDBBundle\Repository;

use Doctrine\Bundle\MongoDBBundle\DependencyInjection\Compiler\ServiceRepositoryCompilerPass;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ODM\MongoDB\Mapping\ClassMetadata;
use Doctrine\ODM\MongoDB\Repository\DocumentRepository;
use Doctrine\ODM\MongoDB\Repository\GridFSRepository;
use Doctrine\ODM\MongoDB\Repository\RepositoryFactory;
use Doctrine\Persistence\ObjectRepository;
use Psr\Container\ContainerInterface;
use RuntimeException;

use function class_exists;
use function is_a;
use function spl_object_id;
use function sprintf;

/**
 * Fetches repositories from the container or falls back to normal creation.
 */
final class ContainerRepositoryFactory implements RepositoryFactory
{
    /** @var array<string, ObjectRepository> */
    private array $managedRepositories = [];

    /** @param ContainerInterface $container A service locator containing the repositories */
    public function __construct(private ContainerInterface $container)
    {
    }

    /**
     * @phpstan-param class-string<T> $documentName
     *
     * @phpstan-return ObjectRepository<T>
     *
     * @template T of object
     */
    public function getRepository(DocumentManager $documentManager, string $documentName): ObjectRepository
    {
        $metadata             = $documentManager->getClassMetadata($documentName);
        $customRepositoryName = $metadata->customRepositoryClassName;

        if ($customRepositoryName !== null) {
            // fetch from the container
            if ($this->container->has($customRepositoryName)) {
                /** @var ObjectRepository<T> $repository */
                $repository = $this->container->get($customRepositoryName);

                if (! $repository instanceof DocumentRepository) {
                    throw new RuntimeException(sprintf('The service "%s" must extend DocumentRepository (or a base class, like ServiceDocumentRepository).', $customRepositoryName));
                }

                return $repository;
            }

            // if not in the container but the class/id implements the interface, throw an error
            if (is_a($customRepositoryName, ServiceDocumentRepositoryInterface::class, true)) {
                throw new RuntimeException(sprintf('The "%s" document repository implements "%s", but its service could not be found. Make sure the service exists and is tagged with "%s".', $customRepositoryName, ServiceDocumentRepositoryInterface::class, ServiceRepositoryCompilerPass::REPOSITORY_SERVICE_TAG));
            }

            if (! class_exists($customRepositoryName)) {
                throw new RuntimeException(sprintf('The "%s" document has a repositoryClass set to "%s", but this is not a valid class. Check your class naming. If this is meant to be a service id, make sure this service exists and is tagged with "%s".', $metadata->name, $customRepositoryName, ServiceRepositoryCompilerPass::REPOSITORY_SERVICE_TAG));
            }

            // allow the repository to be created below
        }

        return $this->getOrCreateRepository($documentManager, $metadata);
    }

    /**
     * @phpstan-param ClassMetadata<T> $metadata
     *
     * @phpstan-return ObjectRepository<T>
     *
     * @template T of object
     */
    private function getOrCreateRepository(DocumentManager $documentManager, ClassMetadata $metadata): ObjectRepository
    {
        $repositoryKey = $metadata->getName() . ':' . spl_object_id($documentManager);
        if (isset($this->managedRepositories[$repositoryKey])) {
            /** @phpstan-var ObjectRepository<T> */
            return $this->managedRepositories[$repositoryKey];
        }

        if ($metadata->customRepositoryClassName) {
            $repositoryClassName = $metadata->customRepositoryClassName;
        } elseif ($metadata->isFile) {
            /** @phpstan-var class-string<GridFSRepository<T>> $repositoryClassName */
            $repositoryClassName = $documentManager->getConfiguration()->getDefaultGridFSRepositoryClassName();
        } else {
            /** @phpstan-var class-string<ObjectRepository<T>> $repositoryClassName */
            $repositoryClassName = $documentManager->getConfiguration()->getDefaultDocumentRepositoryClassName();
        }

        return $this->managedRepositories[$repositoryKey] = new $repositoryClassName($documentManager, $documentManager->getUnitOfWork(), $metadata);
    }
}
