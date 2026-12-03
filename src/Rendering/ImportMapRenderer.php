<?php declare(strict_types=1);

/**
 * @copyright (c) Martin Procházka
 * @license   MIT License
 */

namespace JuniWalk\Tessa\Rendering;

use JuniWalk\Tessa\BundleManager;
use JuniWalk\Tessa\Module;
use InvalidArgumentException;
use Nette\Utils\Html;

final class ImportMapRenderer
{
	private readonly string $wwwDir;

	public function __construct(
		string $wwwDir,
		private readonly string $basePath,
		private readonly BundleManager $bundleManager,
	) {
		$this->wwwDir = rtrim($wwwDir, '/').'/';
	}


	public function render(?string $nonce): string
	{
		$modules = $this->bundleManager->getModules();
		if (!$modules) {
			return '';
		}

		$imports = [];
		foreach ($modules as $name => $module) {
			$name = (string) $name;
			if ($name === '') {
				throw new InvalidArgumentException('Import map specifiers must not be empty.');
			}

			$imports[$name] = $this->createModulePath($module, str_ends_with($name, '/'));
		}

		$json = json_encode(
			['imports' => (object) $imports],
			JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_THROW_ON_ERROR,
		);

		$html = Html::el('script type="importmap"')->setHtml($json);
		if ($nonce !== null) {
			$html->setAttribute('nonce', $nonce);
		}

		return $html.PHP_EOL;
	}


	private function createModulePath(Module $module, bool $prefix): string
	{
		$path = $module->getPath();
		if (preg_match('~^https?://~i', $path)) {
			if (!filter_var($path, FILTER_VALIDATE_URL) || ($prefix && !str_ends_with($path, '/'))) {
				throw new InvalidArgumentException("Invalid import map URL for '{$module->getName()}'.");
			}

			return $path;
		}

		$pathEnd = strcspn($path, '?#');
		$file = substr($path, 0, $pathEnd);
		$suffix = substr($path, $pathEnd);
		$root = realpath($this->wwwDir);
		$resolved = realpath($file);

		if ($root === false || $resolved === false
			|| ($resolved !== $root && !str_starts_with($resolved, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR))
			|| ($prefix ? !is_dir($resolved) || !str_ends_with($file, '/') || $suffix !== '' : !is_file($resolved))) {
			throw new InvalidArgumentException("Import map target for '{$module->getName()}' must be an existing public ".($prefix ? 'directory ending in /' : 'file').".");
		}

		$relative = $resolved === $root ? '' : substr($resolved, strlen(rtrim($root, DIRECTORY_SEPARATOR)) + 1);
		$url = $this->basePath.implode('/', array_map(rawurlencode(...), explode(DIRECTORY_SEPARATOR, $relative)));
		if ($prefix) {
			return $relative === '' ? $url : $url.'/';
		}

		return $url.$suffix;
	}
}
