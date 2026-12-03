<?php declare(strict_types=1);

/**
 * @copyright (c) Martin Procházka
 * @license   MIT License
 */

namespace JuniWalk\Tessa\DI;

use JuniWalk\Tessa\BundleManager;
use JuniWalk\Tessa\Bundles\AssetBundle;
use JuniWalk\Tessa\Commands\TessaWarmUpCommand;
use JuniWalk\Tessa\Module;
use JuniWalk\Tessa\Storage;
use JuniWalk\Tessa\TessaRenderer;
use JuniWalk\Utils\Format;
use Nette\DI\CompilerExtension;
use Nette\DI\Definitions\Statement;
use Nette\DI\InvalidConfigurationException;
use Nette\Schema\Expect;
use Nette\Schema\Schema;

final class TessaExtension extends CompilerExtension
{
	public function getConfigSchema(): Schema
	{
		return Expect::from(new Config, [
			'filters' => Expect::listOf(
				Expect::string()->dynamic()->transform(fn($stmt) => match (true) {
					$stmt instanceof Statement => $stmt,
					is_string($stmt) => new Statement($stmt),
					default => new InvalidConfigurationException,
				})
			),
		])

		->otherItems(Expect::from(new Bundle))
		->skipDefaults();
	}


	/**
	 * @throws InvalidConfigurationException
	 */
	public function loadConfiguration(): void
	{
		$builder = $this->getContainerBuilder();
		$config = $this->getConfig();

		if (!$config instanceof Config) {
			throw new InvalidConfigurationException('Config must be instance of '.Config::class);
		}

		$storage = $builder->addDefinition($this->prefix('storage'))
			->setFactory(Storage::class, [$config->outputDir])
			->addSetup('setCheckLastModified', [$config->checkLastModified])
			->addSetup('setDebugMode', [$config->debugMode]);

		foreach ($config->filters as $filter) {
			$storage->addSetup('addFilter', [$filter]);
		}

		$manager = $builder->addDefinition($this->prefix('manager'))
			->setFactory(BundleManager::class);

		foreach ($config->modules as $moduleName => $path) {
			$manager->addSetup('addModule', [new Statement(Module::class, [
				'name' => (string) $moduleName,
				'path' => $path,
			])]);
		}

		foreach ($config->bundles as $bundleName => $bundle) {
			$stmt = $builder->addDefinition($this->prefix('bundle.'.Format::camelCase($bundleName)))
				->setFactory(AssetBundle::class, [$bundleName])
				->addSetup('setDirectLink', [$bundle->directLink ?? $config->directLink])
				->addSetup('setExtendBundle', [$bundle->extend]);

			if ($bundle->isModule) {
				$stmt->addSetup('setAttribute', ['type', 'module']);
			}

			$stmt->addSetup('setAttribute', ['cookie-consent', $bundle->cookieConsent]);
			$stmt->addSetup('setAttribute', ['crossorigin', $bundle->crossorigin]);
			$stmt->addSetup('setAttribute', ['async', $bundle->async]);
			$stmt->addSetup('setAttribute', ['defer', $bundle->defer]);

			foreach ($bundle->assets as $file) {
				$stmt->addSetup('addAssetFrom', [$file]);
			}

			$manager->addSetup('addBundle', [$stmt]);
		}

		$builder->addDefinition($this->prefix('renderer'))
			->setFactory(TessaRenderer::class, [$builder->parameters['wwwDir']]);

		$builder->addDefinition($this->prefix('warmUp'))
			->setFactory(TessaWarmUpCommand::class);
	}
}
