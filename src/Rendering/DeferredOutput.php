<?php declare(strict_types=1);

/**
 * @copyright (c) Martin Procházka
 * @license   MIT License
 */

namespace JuniWalk\Tessa\Rendering;

use JuniWalk\Tessa\Enums\Type;
use RuntimeException;

final class DeferredOutput
{
	private ?string $placeholderPrefix = null;

	/** @var array<string, array{?Type, ?string}> */
	private array $placeholders = [];

	public function isActive(): bool
	{
		return $this->placeholderPrefix !== null;
	}


	public function addPlaceholder(?Type $type, ?string $bundle): void
	{
		$placeholder = '<!--'.$this->placeholderPrefix.':'.count($this->placeholders).'-->';
		$this->placeholders[$placeholder] = [$type, $bundle];
		echo $placeholder;
	}


	/**
	 * @param callable(): void $render
	 * @param callable(?Type, ?string): string $resolve
	 */
	public function capture(callable $render, callable $resolve): string
	{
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
				function (array $match) use ($resolve): string {
					[$type, $bundle] = $this->placeholders[$match[0]];
					return $resolve($type, $bundle);
				},
				$output,
			);

			if ($output === null) {
				throw new RuntimeException('Unable to resolve asset placeholders: '.preg_last_error_msg());
			}

			return $output;
		} finally {
			while (ob_get_level() > $level) {
				ob_end_clean();
			}

			$this->placeholderPrefix = null;
			$this->placeholders = [];
		}
	}
}
