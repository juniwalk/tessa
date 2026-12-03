<?php declare(strict_types=1);

/**
 * @copyright (c) Martin Procházka
 * @license   MIT License
 */

namespace JuniWalk\Tessa\Rendering;

use JuniWalk\Tessa\Asset;
use JuniWalk\Tessa\Attributes\AssetBundle;
use JuniWalk\Tessa\BundleManager;
use JuniWalk\Tessa\Enums\Type;
use JuniWalk\Tessa\Exceptions\AssetTypeException;
use Nette\Application\UI\Presenter;
use Nette\ComponentModel\IComponent as Component;
use Nette\ComponentModel\IContainer as ComponentContainer;
use Nette\Utils\Html;
use ReflectionClass;
use Throwable;

final class AssetTagRenderer
{
	private readonly string $wwwDir;

	/** @var array<string, bool> */
	private array $history = [];

	public function __construct(
		string $wwwDir,
		private readonly string $basePath,
		private readonly BundleManager $bundleManager,
	) {
		$this->wwwDir = rtrim($wwwDir, '/').'/';
	}


	public function clearHistory(): void
	{
		$this->history = [];
	}


	/**
	 * @param callable(): string $render
	 */
	public function preserveHistoryOnFailure(callable $render): string
	{
		$history = $this->history;

		try {
			return $render();
		} catch (Throwable $error) {
			$this->history = $history;
			throw $error;
		}
	}


	/**
	 * @return Html[]
	 * @throws AssetTypeException
	 */
	public function collectBundleAssets(string $bundle, Type $type): array
	{
		return $this->compile($bundle, $type);
	}


	/**
	 * @return Html[]
	 * @throws AssetTypeException
	 */
	public function collectPresenterAssets(Presenter $presenter, Type $type): array
	{
		$output = [];

		foreach ($this->findAttributes($presenter) as $attribute) {
			if ($attribute->clearPrevious) {
				$output = [];
			}

			$output = array_merge($output, $this->compile($attribute->bundleName, $type));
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
