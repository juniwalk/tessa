<?php declare(strict_types=1);

/**
 * @copyright (c) Martin Procházka
 * @license   MIT License
 */

namespace JuniWalk\Tessa;

use JuniWalk\Tessa\Attributes\AssetBundle;
use JuniWalk\Tessa\Enums\Type;
use JuniWalk\Tessa\Exceptions\AssetTypeException;
use InvalidArgumentException;
use Nette\ComponentModel\IComponent as Component;
use Nette\ComponentModel\IContainer as ComponentContainer;
use Nette\Application\UI\Control;
use Nette\Application\UI\Presenter;
use Nette\Http\IRequest as HttpRequest;
use Nette\Utils\Html;
use ReflectionClass;
use RuntimeException;
use Throwable;

final class TessaRenderer extends Control
{
	private readonly string $basePath;
	private readonly string $wwwDir;

	/** @var array<string, bool> */
	private array $history = [];

	private ?string $placeholderPrefix = null;

	/** @var array<string, array{?Type, ?string}> */
	private array $placeholders = [];

	public function __construct(
		string $wwwDir,
		HttpRequest $httpRequest,
		private readonly BundleManager $bundleManager,
	) {
		$this->basePath = $httpRequest->getUrl()->getBasePath();
		$this->wwwDir = rtrim($wwwDir, '/').'/';
	}


	public function clearHistory(): void
	{
		$this->history = [];
	}


	/**
	 * @param callable(): void $render
	 */
	public function renderDeferred(callable $render): void
	{
		if ($this->placeholderPrefix !== null) {
			$render();
			return;
		}

		$history = $this->history;
		$level = ob_get_level();
		$this->placeholderPrefix = 'tessa-'.bin2hex(random_bytes(16));

		ob_start(fn() => '');

		try {
			$render();
			if (ob_get_level() !== $level + 1) {
				throw new RuntimeException('Template changed the output buffer nesting level.');
			}

			$output = ob_get_clean();
			if ($output === false) {
				throw new RuntimeException('Unable to capture template output.');
			}

			$output = preg_replace_callback(
				'~<!--'.$this->placeholderPrefix.':\d+-->~',
				function (array $match): string {
					[$type, $bundle] = $this->placeholders[$match[0]];
					if ($type === null) {
						return $this->createImportMap($bundle);
					}

					return implode(PHP_EOL, $this->collectAssets($type, $bundle)).PHP_EOL;
				},
				$output,
			);

			if ($output === null) {
				throw new RuntimeException('Unable to resolve asset placeholders: '.preg_last_error_msg());
			}
		} catch (Throwable $error) {
			$this->history = $history;
			throw $error;
		} finally {
			while (ob_get_level() > $level) {
				ob_end_clean();
			}

			$this->placeholderPrefix = null;
			$this->placeholders = [];
		}

		echo $output;
	}


	public function renderCss(?string $bundle = null): void
	{
		$this->renderType(Type::StyleSheet, $bundle);
	}


	public function renderJs(?string $bundle = null): void
	{
		$this->renderType(Type::JavaScript, $bundle);
	}


	public function renderImportMap(?string $nonce = null): void
	{
		if ($this->placeholderPrefix !== null) {
			$this->addPlaceholder(null, $nonce);
			return;
		}

		echo $this->createImportMap($nonce);
	}


	/**
	 * @throws AssetTypeException
	 */
	public function renderType(Type|string $type, ?string $bundle = null): void
	{
		$type = Type::make($type, false) ?? $type;

		if (!$type instanceof Type) {
			throw AssetTypeException::fromType($type);
		}

		if ($this->placeholderPrefix !== null) {
			$this->addPlaceholder($type, $bundle);
			return;
		}

		$this->print($this->collectAssets($type, $bundle));
	}


	private function addPlaceholder(?Type $type, ?string $bundle): void
	{
		$placeholder = '<!--'.$this->placeholderPrefix.':'.count($this->placeholders).'-->';
		$this->placeholders[$placeholder] = [$type, $bundle];
		echo $placeholder;
	}


	private function createImportMap(?string $nonce): string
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


	/**
	 * @throws AssetTypeException
	 */
	public function render(Type|string $type): void
	{
		$this->renderType($type);
	}


	/**
	 * @return Html[]
	 * @throws AssetTypeException
	 */
	private function collectAssets(Type $type, ?string $bundle = null): array
	{
		if ($bundle !== null) {
			return $this->compile($bundle, $type);
		}

		$control = $this->getPresenter();
		$attrs = $this->findAttributes($control);

		$output = [];

		foreach ($attrs as $attr) {
			if ($attr->clearPrevious) {
				$output = [];
			}

			$assets = $this->compile($attr->bundleName, $type);
			$output = array_merge($output, $assets);
		}

		return $output;
	}


	/**
	 * @return Html[]
	 * @throws AssetTypeException
	 */
	private function compile(string $bundle, Type $type): array
	{
		$assets = $this->bundleManager->compile($bundle, $type);
		$create = match ($type) {
			Type::StyleSheet => $this->createStyleSheet(...),
			Type::JavaScript => $this->createJavaScript(...),

			default => throw AssetTypeException::fromType($type),
		};

		$output = [];

		foreach ($assets as $asset) {
			$output[] = $create($asset);
		}

		return array_filter($output);
	}


	/**
	 * @param Html[] $assets
	 */
	private function print(array $assets): void
	{
		echo implode(PHP_EOL, $assets).PHP_EOL;
	}


	private function createStyleSheet(Asset $asset): ?Html
	{
		$path = $this->createFilePath($asset);

		if ($this->history[$path] ?? false) {
			return null;
		}

		$html = Html::el('link rel="stylesheet"')
			->setHref($path);

		$this->history[$path] = true;
		return $html;
	}


	private function createJavaScript(Asset $asset): ?Html
	{
		$path = $this->createFilePath($asset);
		$type = $asset->getAttribute('type');

		if ($this->history[$path] ?? false) {
			return null;
		}

		$html = Html::el('script type="text/javascript"')
			->addAttributes($asset->getAttributes())
			->setSrc($path);

		if ($asset->getAttribute('cookie-consent')) {
			$html->setAttribute('type', 'text/plain');
		}

		if ($asset->isModule() || $type === 'module') {
			$html->setAttribute('type', 'module');
		}

		$this->history[$path] = true;
		return $html;
	}


	private function createFilePath(Asset $asset): string
	{
		return str_replace($this->wwwDir, $this->basePath, $asset->getPath());
	}


	/**
	 * @return AssetBundle[]
	 */
	private function findAttributes(Component $control): array
	{
		$class = new ReflectionClass($control);
		$attrs = [];

		if ($parent = $class->getParentClass()) {
			$items = $parent->getAttributes(AssetBundle::class);
			$attrs = array_merge($attrs, $items);
		}

		$items = $class->getAttributes(AssetBundle::class);
		$attrs = array_merge($attrs, $items);

		if ($control instanceof Presenter && $view = $control->getAction()) {
			$viewAction = Presenter::formatActionMethod($view);
			$viewRender = Presenter::formatRenderMethod($view);

			if ($class->hasMethod($viewAction)) {
				$items = $class->getMethod($viewAction)->getAttributes(AssetBundle::class);
				$attrs = array_merge($attrs, $items);
			}

			if ($class->hasMethod($viewRender)) {
				$items = $class->getMethod($viewRender)->getAttributes(AssetBundle::class);
				$attrs = array_merge($attrs, $items);
			}
		}

		$attrs = array_map(fn($x) => $x->newInstance(), $attrs);

		if ($control instanceof ComponentContainer) {
			foreach ($control->getComponents() as $component) {
				$attrs = array_merge($attrs, $this->findAttributes($component));
			}
		}

		return $attrs;
	}
}
