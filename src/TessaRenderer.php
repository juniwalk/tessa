<?php declare(strict_types=1);

/**
 * @copyright (c) Martin Procházka
 * @license   MIT License
 */

namespace JuniWalk\Tessa;

use JuniWalk\Tessa\Enums\Type;
use JuniWalk\Tessa\Exceptions\AssetTypeException;
use JuniWalk\Tessa\Rendering\AssetTagRenderer;
use JuniWalk\Tessa\Rendering\DeferredOutput;
use JuniWalk\Tessa\Rendering\ImportMapRenderer;
use Nette\Application\UI\Control;
use Nette\Http\IRequest as HttpRequest;
use Nette\Utils\Html;

final class TessaRenderer extends Control
{
	private readonly AssetTagRenderer $assetTagRenderer;
	private readonly ImportMapRenderer $importMapRenderer;
	private readonly DeferredOutput $deferredOutput;

	public function __construct(
		string $wwwDir,
		HttpRequest $httpRequest,
		BundleManager $bundleManager,
	) {
		$basePath = $httpRequest->getUrl()->getBasePath();
		$this->assetTagRenderer = new AssetTagRenderer($wwwDir, $basePath, $bundleManager);
		$this->importMapRenderer = new ImportMapRenderer($wwwDir, $basePath, $bundleManager);
		$this->deferredOutput = new DeferredOutput;
	}


	public function clearHistory(): void
	{
		$this->assetTagRenderer->clearHistory();
	}


	/**
	 * @param callable(): void $render
	 */
	public function renderDeferred(callable $render): void
	{
		if ($this->deferredOutput->isActive()) {
			$render();
			return;
		}

		$output = $this->assetTagRenderer->preserveHistoryOnFailure(
			fn(): string => $this->deferredOutput->capture(
				$render,
				fn(?Type $type, ?string $bundle): string => $type === null
					? $this->importMapRenderer->render($bundle)
					: implode(PHP_EOL, $this->collectAssets($type, $bundle)).PHP_EOL,
			),
		);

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
		if ($this->deferredOutput->isActive()) {
			$this->deferredOutput->addPlaceholder(null, $nonce);
			return;
		}

		echo $this->importMapRenderer->render($nonce);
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

		if ($this->deferredOutput->isActive()) {
			$this->deferredOutput->addPlaceholder($type, $bundle);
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
			return $this->assetTagRenderer->collectBundleAssets($bundle, $type);
		}

		return $this->assetTagRenderer->collectPresenterAssets($this->getPresenter(), $type);
	}


	/**
	 * @param Html[] $assets
	 */
	private function print(array $assets): void
	{
		echo implode(PHP_EOL, $assets).PHP_EOL;
	}
}
