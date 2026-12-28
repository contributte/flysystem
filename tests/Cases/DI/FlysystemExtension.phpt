<?php declare(strict_types = 1);

namespace Tests\Cases\DI;

/**
 * Test: DI\FlysystemExtension
 */

use Contributte\Flysystem\DI\FlysystemExtension;
use Contributte\Tester\Environment;
use Contributte\Tester\Toolkit;
use Contributte\Tester\Utils\ContainerBuilder;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\MountManager;
use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\ContainerLoader;
use Nette\DI\Definitions\Statement;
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
