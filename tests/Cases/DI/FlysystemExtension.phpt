<?php declare(strict_types = 1);

namespace Tests\Cases\DI;

/**
 * Test: DI\FlysystemExtension
 */

use Contributte\Flysystem\DI\FlysystemExtension;
use Contributte\Tester\Environment;
use Contributte\Tester\Toolkit;
use Contributte\Tester\Utils\ContainerBuilder;
use Contributte\Tester\Utils\Neonkit;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\MountManager;
use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\ContainerLoader;
use Nette\DI\Definitions\Statement;
use Nette\DI\MissingServiceException;
use ReflectionProperty;
use Tester\Assert;
use Tester\FileMock;

require_once __DIR__ . '/../../bootstrap.php';

Toolkit::test(function (): void {
	$loader = new ContainerLoader(Environment::getTmpDir(), true);
	$class = $loader->load(function (Compiler $compiler): void {
		$compiler->addConfig(['parameters' => ['appDir' => Environment::getTmpDir() . '/cache']]);
		$compiler->addExtension('flysystem', new FlysystemExtension());
		$compiler->loadConfig(FileMock::create('
		services:
			baz: League\Flysystem\InMemory\InMemoryFilesystemAdapter()

		flysystem:
			filesystem:
				default:
					adapter: League\Flysystem\Local\LocalFilesystemAdapter(%appDir%/defaultStorage)
					autowired: true
				foo:
					adapter:
						type: League\Flysystem\Local\LocalFilesystemAdapter
						arguments:
							- %appDir%/fooStorage
				bar:
					adapter: League\Flysystem\InMemory\InMemoryFilesystemAdapter
					autowired: false
				baz:
					adapter: @baz
					autowired: false
', 'neon'));
	}, 1);

	/** @var Container $container */
	$container = new $class();

	/** @var Filesystem $filesystem */
	$filesystem = $container->getByType(Filesystem::class);
	$adapterReflectionProperty = new ReflectionProperty($filesystem, 'adapter');
	Assert::type(LocalFilesystemAdapter::class, $adapterReflectionProperty->getValue($filesystem));

	/** @var Filesystem $filesystem */
	$filesystem = $container->getService('flysystem.filesystem.foo');
	$adapterReflectionProperty = new ReflectionProperty($filesystem, 'adapter');
	Assert::type(LocalFilesystemAdapter::class, $adapterReflectionProperty->getValue($filesystem));

	/** @var Filesystem $filesystem */
	$filesystem = $container->getService('flysystem.filesystem.bar');
	$adapterReflectionProperty = new ReflectionProperty($filesystem, 'adapter');
	Assert::type(InMemoryFilesystemAdapter::class, $adapterReflectionProperty->getValue($filesystem));

	/** @var MountManager $mountManager */
	$mountManager = $container->getByType(MountManager::class);
	$filesystemReflectionProperty = new ReflectionProperty($mountManager, 'filesystems');
	$filesystem = $filesystemReflectionProperty->getValue($mountManager)['default'];
	$adapterReflectionProperty = new ReflectionProperty($filesystem, 'adapter');
	Assert::type(LocalFilesystemAdapter::class, $adapterReflectionProperty->getValue($filesystem));
});

// Adapters are not autowired, only the existing service is
Toolkit::test(function (): void {
	$adapters = [
		'class' => InMemoryFilesystemAdapter::class,
		'statement' => new Statement(InMemoryFilesystemAdapter::class),
		'definition' => ['type' => InMemoryFilesystemAdapter::class],
		'service' => '@adapter',
	];

	foreach ($adapters as $form => $adapter) {
		$container = ContainerBuilder::of()
			->withCompiler(function (Compiler $compiler) use ($adapter): void {
				$compiler->addExtension('flysystem', new FlysystemExtension());
				$compiler->addConfig([
					'services' => ['adapter' => InMemoryFilesystemAdapter::class],
					'flysystem' => ['filesystem' => ['default' => ['adapter' => $adapter]]],
				]);
			})->build();

		Assert::same($container->getService('adapter'), $container->getByType(InMemoryFilesystemAdapter::class), $form);

		$filesystem = $container->getService('flysystem.filesystem.default');
		$usedAdapter = (new ReflectionProperty($filesystem, 'adapter'))->getValue($filesystem);
		Assert::type(InMemoryFilesystemAdapter::class, $usedAdapter, $form);
		Assert::same($form === 'service', $usedAdapter === $container->getService('adapter'), $form);
	}
});

// Autowired filesystem takes precedence over mount manager
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('flysystem', new FlysystemExtension());
			$compiler->addConfig(Neonkit::load(<<<'NEON'
				flysystem:
					filesystem:
						default:
							adapter: League\Flysystem\InMemory\InMemoryFilesystemAdapter
							autowired: true
						foo:
							adapter: League\Flysystem\InMemory\InMemoryFilesystemAdapter
			NEON));
		})->build();

	$filesystem = $container->getService('flysystem.filesystem.default');
	Assert::same($filesystem, $container->getByType(Filesystem::class));
	Assert::same($filesystem, $container->getByType(FilesystemOperator::class));
	Assert::type(MountManager::class, $container->getByType(MountManager::class));
});

// Mount manager is autowired as filesystem operator when there is no autowired filesystem
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('flysystem', new FlysystemExtension());
			$compiler->addConfig(Neonkit::load(<<<'NEON'
				flysystem:
					filesystem:
						default:
							adapter: League\Flysystem\InMemory\InMemoryFilesystemAdapter
			NEON));
		})->build();

	Assert::same($container->getByType(MountManager::class), $container->getByType(FilesystemOperator::class));
	Assert::null($container->getByType(Filesystem::class, false));
});

// Multiple autowired filesystems are ambiguous, mount manager is not used instead of them
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('flysystem', new FlysystemExtension());
			$compiler->addConfig(Neonkit::load(<<<'NEON'
				flysystem:
					filesystem:
						default:
							adapter: League\Flysystem\InMemory\InMemoryFilesystemAdapter
							autowired: true
						foo:
							adapter: League\Flysystem\InMemory\InMemoryFilesystemAdapter
							autowired: true
			NEON));
		})->build();

	foreach ([Filesystem::class, FilesystemOperator::class] as $type) {
		Assert::exception(
			fn () => $container->getByType($type),
			MissingServiceException::class,
			sprintf('Multiple services of type %s found: flysystem.filesystem.default, flysystem.filesystem.foo.', $type)
		);
	}

	Assert::type(MountManager::class, $container->getByType(MountManager::class));
});

// Unused plugins options are accepted
Toolkit::test(function (): void {
	$container = ContainerBuilder::of()
		->withCompiler(function (Compiler $compiler): void {
			$compiler->addExtension('flysystem', new FlysystemExtension());
			$compiler->addConfig(Neonkit::load(<<<'NEON'
				flysystem:
					filesystem:
						default:
							adapter: League\Flysystem\InMemory\InMemoryFilesystemAdapter
							autowired: true
							plugins: [Unknown\FilesystemPlugin]
					mountManager:
						plugins: [Unknown\MountManagerPlugin]
					plugins: [Unknown\Plugin]
			NEON));
		})->build();

	$container->getByType(Filesystem::class)->write('file.txt', 'content');

	Assert::same('content', $container->getByType(MountManager::class)->read('default://file.txt'));
});
