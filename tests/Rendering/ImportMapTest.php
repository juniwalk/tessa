<?php declare(strict_types=1);

use JuniWalk\Tessa\BundleManager;
use JuniWalk\Tessa\Module;
use JuniWalk\Tessa\Storage;
use JuniWalk\Tessa\TessaRenderer;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Tester\Assert;
use Tester\TestCase;
use Tracy\Helpers as Output;

require __DIR__.'/../bootstrap.php';

/**
 * @testCase
 */
final class ImportMapTest extends TestCase
{
	private function renderer(Module ...$modules): TessaRenderer
	{
		$manager = new BundleManager(new Storage(sys_get_temp_dir()));
		foreach ($modules as $module) {
			$manager->addModule($module);
		}

		return new TessaRenderer(
			DocumentRoot,
			new Request(new UrlScript('https://example.test/sub/index.php')),
			$manager,
		);
	}


	public function testNumericSpecifierAndSafeJson(): void
	{
		$renderer = $this->renderer(
			new Module('0', 'https://example.test/module.js?one=1&two=2'),
		);
		$output = Output::capture(fn() => $renderer->renderImportMap());
		preg_match('#^<script type="importmap">(.*?)</script>\\s*$#s', $output, $match);
		Assert::equal(
			(object) ['imports' => (object) ['0' => 'https://example.test/module.js?one=1&two=2']],
			json_decode($match[1], flags: JSON_THROW_ON_ERROR),
		);

		$renderer = $this->renderer(new Module('</script><script>', 'https://example.test/module.js'));
		$output = Output::capture(fn() => $renderer->renderImportMap());
		Assert::same(1, substr_count($output, '</script>'));
		Assert::same(1, substr_count($output, '<script'));
		preg_match('#^<script type="importmap">(.*?)</script>\\s*$#s', $output, $match);
		Assert::equal(
			(object) ['imports' => (object) ['</script><script>' => 'https://example.test/module.js']],
			json_decode($match[1], flags: JSON_THROW_ON_ERROR),
		);
	}


	public function testPublicFilesAndPrefixes(): void
	{
		$file = AssetsStorage.'/module.mjs';
		$renderer = $this->renderer(
			new Module('example', $file.'?a=1&b=2#part'),
			new Module('assets/', AssetsStorage.'/'),
			new Module('root/', DocumentRoot.'/'),
		);
		$output = Output::capture(fn() => $renderer->renderImportMap());
		preg_match('#<script type="importmap">(.*?)</script>#s', $output, $match);
		Assert::same([
			'imports' => [
				'example' => '/sub/assets/module.mjs?a=1&b=2#part',
				'assets/' => '/sub/assets/',
				'root/' => '/sub/',
			],
		], json_decode($match[1], true, flags: JSON_THROW_ON_ERROR));
	}


	public function testImportMapNonce(): void
	{
		$renderer = $this->renderer(new Module('example', AssetsStorage.'/module.mjs'));
		$output = Output::capture(fn() => $renderer->renderImportMap('a"b\'c'));
		Assert::contains('nonce=\'a"b&#39;c\'', $output);

		$output = Output::capture(fn() => $renderer->renderDeferred(
			fn() => $renderer->renderImportMap('deferred-nonce'),
		));
		Assert::contains('nonce="deferred-nonce"', $output);
	}


	public function testInvalidTargetsAndEncodingFailExplicitly(): void
	{
		foreach ([
			new Module('outside', __FILE__),
			new Module('traversal', AssetsStorage.'/../../../composer.json'),
			new Module('missing', AssetsStorage.'/missing.mjs'),
			new Module('directory/', AssetsStorage),
			new Module('directory', AssetsStorage.'/'),
			new Module('remote/', 'https://example.test/package'),
			new Module('', AssetsStorage.'/module.mjs'),
		] as $module) {
			$renderer = $this->renderer($module);
			Assert::exception(fn() => $renderer->renderImportMap(), InvalidArgumentException::class);
		}

		$renderer = $this->renderer(new Module("\xff", 'https://example.test/module.js'));
		Assert::exception(fn() => $renderer->renderImportMap(), JsonException::class);
	}


	public function testDeferredEmptyMapAndFailure(): void
	{
		$renderer = $this->renderer();
		Assert::same('', Output::capture(fn() => $renderer->renderDeferred(fn() => $renderer->renderImportMap())));

		$manager = new BundleManager(new Storage(sys_get_temp_dir()));
		$renderer = new TessaRenderer(DocumentRoot, new Request(new UrlScript('https://example.test/')), $manager);
		$output = Output::capture(fn() => $renderer->renderDeferred(function () use ($renderer, $manager): void {
			$renderer->renderImportMap();
			$manager->addModule(new Module('late', AssetsStorage.'/module.mjs'));
		}));
		Assert::contains('"late"', $output);

		$renderer = $this->renderer(new Module('missing', AssetsStorage.'/missing.mjs'));
		$output = Output::capture(function () use ($renderer): void {
			Assert::exception(
				fn() => $renderer->renderDeferred(function () use ($renderer): void {
					echo 'partial';
					$renderer->renderImportMap();
				}),
				InvalidArgumentException::class,
			);
		});
		Assert::same('', $output);
	}
}

(new ImportMapTest)->run();
