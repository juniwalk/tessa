<?php declare(strict_types=1);

/**
 * @copyright (c) Martin Procházka
 * @license   MIT License
 */

namespace JuniWalk\Tessa\Bridges\Latte;

use JuniWalk\Tessa\TessaRenderer;
use Latte\Compiler\Nodes\AuxiliaryNode;
use Latte\Compiler\Nodes\FragmentNode;
use Latte\Compiler\Nodes\TemplateNode;
use Latte\Compiler\PrintContext;
use Latte\ContentType;
use Latte\Extension;

final class TessaExtension extends Extension
{
	public function __construct(
		private readonly TessaRenderer $renderer,
	) {
	}


	public function getProviders(): array
	{
		return ['tessaAssets' => $this];
	}


	public function getPasses(): array
	{
		return [
			'tessaAssets' => self::order($this->wrapTemplate(...), after: '*'),
		];
	}


	private function wrapTemplate(TemplateNode $template): void
	{
		if ($template->contentType !== ContentType::Html) {
			return;
		}

		$template->main = new FragmentNode([
			new AuxiliaryNode(
				fn(PrintContext $context, FragmentNode $body): string => $context->format(
					<<<'PHP'
						$this->global->tessaAssets->render(function (array $ʟ_args): void {
							extract($ʟ_args);
							%node
						}, get_defined_vars(), $this->global->uiControl->snippetMode ?? false);
						PHP,
					$body,
				),
				[$template->main],
			),
		]);
	}


	/**
	 * @param callable(array<string, mixed>): void $render
	 * @param array<string, mixed> $params
	 */
	public function render(callable $render, array $params, bool $snippetMode): void
	{
		if ($snippetMode) {
			$render($params);
			return;
		}

		$this->renderer->renderDeferred(fn() => $render($params));
	}
}
