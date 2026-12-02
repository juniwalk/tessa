<?php declare(strict_types=1);

/**
 * @copyright (c) Martin Procházka
 * @license   MIT License
 */

namespace JuniWalk\Tessa;

use JuniWalk\Tessa\Attributes\AssetBundle;
use JuniWalk\Tessa\Enums\Type;
use JuniWalk\Tessa\Exceptions\AssetTypeException;
use JuniWalk\Tessa\Module;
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

	/** @var array<string, array{Type, ?string}> */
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


	public function renderImportMap(): void
	{
		if (!$modules = $this->bundleManager->getModules()) {
			return;
		}

		foreach ($modules as $name => $module) {
			$modules[$name] = $this->createFilePath($module);
		}

		$importmap = json_encode(['imports' => $modules], JSON_PRETTY_PRINT);

		if (!$importmap) {
			return;
		}

		echo Html::el('script type="importmap"', $importmap).PHP_EOL;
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
			$placeholder = '<!--'.$this->placeholderPrefix.':'.count($this->placeholders).'-->';
			$this->placeholders[$placeholder] = [$type, $bundle];
			echo $placeholder;
			return;
		}

		$this->print($this->collectAssets($type, $bundle));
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


	private function createFilePath(Asset|Module $asset): string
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
