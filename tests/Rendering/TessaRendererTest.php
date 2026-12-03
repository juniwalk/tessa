<?php declare(strict_types=1);

/**
 * @copyright Martin Procházka (c) 2024
 * @license   MIT License
 */

use JuniWalk\Tessa\Attributes\AssetBundle;
use JuniWalk\Tessa\Bridges\Latte\TessaExtension as TessaLatteExtension;
use JuniWalk\Tessa\BundleManager;
use JuniWalk\Tessa\Enums\Type;
use JuniWalk\Tessa\Exceptions\AssetTypeException;
use JuniWalk\Tessa\Exceptions\BundleNotFoundException;
use JuniWalk\Tessa\Module;
use JuniWalk\Tessa\TessaRenderer;
use JuniWalk\Tessa\Traits\AssetManager;
use Latte\Engine;
use Latte\Loaders\StringLoader;
use Nette\Bridges\ApplicationLatte\Template;
use Nette\Bridges\ApplicationLatte\UIExtension;
use Nette\ComponentModel\Component;
use Nette\ComponentModel\Container as ComponentContainer;
use Nette\Application\UI\Control;
use Nette\Application\UI\Presenter;
use Nette\DI\Container;
use Tester\Assert;
use Tester\Helpers as FileSystem;
use Tester\TestCase;
use Tracy\Helpers as Output;

require __DIR__.'/../bootstrap.php';

#[AssetBundle('default')]
class TessaPresenter extends Presenter
{
	use AssetManager;

	#[AssetBundle('calendar')]
	public function actionDefault(): void {}

	#[AssetBundle('calendar', true)]
	public function actionPartial(): void {}

	protected function createComponentLazy(): LazyNajaControl
	{
		return new LazyNajaControl;
	}

	protected function createComponentClearCalendar(): ClearCalendarComponent
	{
		return new ClearCalendarComponent;
	}
}

#[AssetBundle('calendar', true)]
class ClearCalendarComponent extends Control
{
	public function render(): void
	{
		echo '<div>Calendar</div>';
	}
}

#[AssetBundle('naja')]
class NajaComponent extends Component
{
}

#[AssetBundle('naja')]
class LazyNajaControl extends Control
{
	public int $renderCount = 0;

	public function render(): void
	{
		$this->renderCount++;

		/** @var Template $template */
		$template = $this->getTemplate();
		$template->getLatte()->setLoader(new StringLoader);
		$template->render('<div>Lazy component</div>');
	}
}

/**
 * @testCase
 */
final class TessaRendererTest extends TestCase
{
	private TessaRenderer $tessa;
	private Container $container;

	public function __construct() {
		$this->container = createContainer();
	}

	public function setUp() {
		$presenter = $this->container->createInstance(TessaPresenter::class);
		$this->container->callInjects($presenter);

		$this->tessa = $presenter->getComponent('tessa');
		$this->tessa->clearHistory();
	}

	public function tearDown() {
		$presenter = $this->tessa->getParent();
		$presenter?->removeComponent($this->tessa);

		FileSystem::purge(OutputStorage);
		unset($this->tessa);
	}


	public function testRenderClassicAssets(): void
	{
		$output = Output::capture(fn() => $this->tessa->renderJs('default'));

		Assert::contains('/static/defaultjs-script.js', $output);
		Assert::contains('/assets/module.mjs', $output);

		Assert::notContains('defer', $output);
	}


	public function testRenderAutoAssets(): void
	{
		$this->tessa->getPresenter()->changeAction('default');
		$output = Output::capture(fn() => $this->tessa->renderJs());

		Assert::contains('/static/defaultjs-script.js', $output);
		Assert::contains('/assets/module.mjs', $output);
		Assert::contains('/assets/fullcalendar.mjs', $output);
	}


	public function testRenderClearPreviousAssets(): void
	{
		$this->tessa->getPresenter()->changeAction('partial');
		$output = Output::capture(fn() => $this->tessa->renderJs());

		Assert::notContains('/static/defaultjs-script.js', $output);
		Assert::notContains('/assets/module.mjs', $output);
		Assert::contains('/assets/fullcalendar.mjs', $output);

		Assert::contains('defer', $output);
	}

	public function testRenderNestedComponentAssets(): void
	{
		$presenter = $this->tessa->getPresenter();
		$presenter->changeAction('partial');
		$container = new ComponentContainer;
		$nested = new ComponentContainer;
		$nested->addComponent(new NajaComponent, 'naja');
		$container->addComponent($nested, 'nested');
		$presenter->addComponent($container, 'container');

		$output = Output::capture(fn() => $this->tessa->renderJs());

		Assert::contains('/assets/fullcalendar.mjs', $output);
		Assert::contains('/static/najajs-overlay-extension.js', $output);
		Assert::notContains('/static/defaultjs-script.js', $output);
	}


	public function testNestedClearPreviousAssets(): void
	{
		$presenter = $this->tessa->getPresenter();
		$presenter->changeAction('other');
		$container = new ComponentContainer;
		$container->addComponent(new ClearCalendarComponent, 'calendar');
		$presenter->addComponent($container, 'container');
		$presenter->addComponent(new NajaComponent, 'naja');

		$output = Output::capture(fn() => $this->tessa->renderJs());

		Assert::notContains('/static/defaultjs-script.js', $output);
		Assert::notContains('/assets/module.mjs', $output);
		Assert::contains('/assets/fullcalendar.mjs', $output);
		Assert::contains('/static/najajs-overlay-extension.js', $output);
	}


	public function testRenderCapturedLazyComponentAssets(): void
	{
		$presenter = $this->tessa->getPresenter();
		$presenter->changeAction('other');

		Assert::false(array_key_exists('lazy', iterator_to_array($presenter->getComponents())));

		$output = Output::capture(function () use ($presenter): void {
			$body = Output::capture(function () use ($presenter): void {
				/** @var LazyNajaControl $component */
				$component = $presenter->getComponent('lazy');
				$component->render();
			});

			echo '<html><head>';
			$this->tessa->renderJs();
			echo '</head><body>'.$body.'</body></html>';
		});

		Assert::true(array_key_exists('lazy', iterator_to_array($presenter->getComponents())));
		Assert::contains('/static/defaultjs-script.js', $output);
		Assert::match(
			'<html><head>%A%/static/najajs-overlay-extension.js%A%</head><body><div>Lazy component</div></body></html>',
			$output,
		);
	}


	public function testRenderLazyComponentAssets(): void
	{
		$presenter = $this->tessa->getPresenter();
		$presenter->changeAction('other');

		Assert::false(array_key_exists('lazy', iterator_to_array($presenter->getComponents())));

		$latte = $this->createLatte([
			'layout' => '<html><head>{control tessa:css}{control tessa:js}{control tessa:js \'naja\'}</head><body>{include content}</body></html>',
			'page' => '{layout layout}{block content}{control lazy}{/block}',
		]);
		$output = $latte->renderToString('page');

		Assert::true(array_key_exists('lazy', iterator_to_array($presenter->getComponents())));
		/** @var LazyNajaControl $component */
		$component = $presenter->getComponent('lazy');
		Assert::same(1, $component->renderCount);
		Assert::contains('/static/defaultcss-style.css', $output);
		Assert::contains('/static/najacss-style.css', $output);
		Assert::contains('/static/defaultjs-script.js', $output);
		Assert::same(1, substr_count($output, '/static/najajs-overlay-extension.js'));
		Assert::match(
			'<html><head>%A%/static/najacss-style.css%A%/static/najajs-overlay-extension.js%A%</head><body><div>Lazy component</div></body></html>',
			$output,
		);
		Assert::notContains('<!--tessa-', $output);

		$this->tessa->clearHistory();
		Assert::same($output, $latte->renderToString('page'));
		Assert::same(2, $component->renderCount);
	}


	public function testDeferredAssetsFollowOutputOrder(): void
	{
		$latte = $this->createLatte([
			'page' => '{capture $body}{control tessa:js \'naja\'}{/capture}<head>{control tessa:js \'naja\'}</head><body>{$body}</body>',
		]);

		Assert::match(
			'#^<head>.*?/static/najajs-overlay-extension\.js.*?</head><body>\s*</body>$#s',
			$latte->renderToString('page'),
		);
	}


	public function testDeferredImportMapIncludesLateModules(): void
	{
		$manager = $this->container->getByType(BundleManager::class);
		$latte = $this->createLatte([
			'page' => '<head>{control tessa:importMap $nonce}{control tessa:js \'module\'}</head><body>{registerModule()}</body>',
		]);
		$latte->addFunction('registerModule', function () use ($manager): void {
			$manager->addModule(new Module('late', AssetsStorage.'/fullcalendar.mjs'));
		});

		$output = $latte->renderToString('page', ['nonce' => 'test-nonce']);
		Assert::match('#^<head><script type="importmap" nonce="test-nonce">(.*?)</script>\\s*<script type="module"#s', $output);
		preg_match('#<script type="importmap" nonce="test-nonce">(.*?)</script>#s', $output, $match);
		Assert::same([
			'imports' => [
				'example' => '/assets/module.mjs',
				'0' => 'https://example.test/module.mjs?one=1&two=2',
				'late' => '/assets/fullcalendar.mjs',
			],
		], json_decode($match[1], true, flags: JSON_THROW_ON_ERROR));
		Assert::notContains('<!--tessa-', $output);
	}


	public function testDeferredRenderingFailure(): void
	{
		$latte = $this->createLatte([
			'page' => '{control tessa:js}{control lazy}{fail()}',
		]);
		$latte->addFunction('fail', fn() => throw new RuntimeException('Rendering failed.'));
		$level = ob_get_level();

		$output = Output::capture(function () use ($latte): void {
			Assert::exception(
				fn() => $latte->render('page'),
				RuntimeException::class,
				'Rendering failed.',
			);
		});

		Assert::same('', $output);
		Assert::same($level, ob_get_level());

		$output = Output::capture(fn() => $this->tessa->renderJs());
		Assert::contains('/static/defaultjs-script.js', $output);
		Assert::contains('/static/najajs-overlay-extension.js', $output);
	}


	public function testDeferredCompilationFailure(): void
	{
		$latte = $this->createLatte([
			'page' => '{control tessa:js \'default\'}{control tessa:js \'missing\'}',
		]);
		$output = Output::capture(function () use ($latte): void {
			Assert::exception(
				fn() => $latte->render('page'),
				BundleNotFoundException::class,
				'missing',
			);
		});

		Assert::same('', $output);
		$output = Output::capture(fn() => $this->tessa->renderJs('default'));
		Assert::contains('/static/defaultjs-script.js', $output);
		Assert::contains('/assets/module.mjs', $output);
	}


	public function testDeferredLazyClearPreviousAssets(): void
	{
		$this->tessa->getPresenter()->changeAction('other');
		$latte = $this->createLatte([
			'page' => '<head>{control tessa:js}</head><body>{control lazy}{control clearCalendar}</body>',
		]);
		$output = $latte->renderToString('page');

		Assert::contains('/assets/fullcalendar.mjs', $output);
		Assert::notContains('/static/defaultjs-script.js', $output);
		Assert::notContains('/assets/module.mjs', $output);
		Assert::notContains('/static/najajs-overlay-extension.js', $output);
		Assert::contains('<div>Lazy component</div>', $output);
		Assert::contains('<div>Calendar</div>', $output);
	}


	public function testSnippetAssetsRemainImmediate(): void
	{
		$presenter = $this->tessa->getPresenter();
		$presenter->snippetMode = true;
		$presenter->redrawControl('content');
		$latte = $this->createLatte([
			'page' => '{snippet content}{control tessa:js \'naja\'}{/snippet}',
		]);
		$latte->renderToString('page');
		$snippet = $presenter->getPayload()->snippets[$presenter->getSnippetId('content')];

		Assert::contains('/static/najajs-overlay-extension.js', $snippet);
		Assert::notContains('<!--tessa-', $snippet);
	}


	/**
	 * @param array<string, string> $templates
	 */
	private function createLatte(array $templates): Engine
	{
		$latte = new Engine;
		$latte->setLoader(new StringLoader($templates));
		$latte->addExtension(new UIExtension($this->tessa->getPresenter()));
		$latte->addExtension(new TessaLatteExtension($this->tessa));
		return $latte;
	}


	public function testRenderInvalidType(): void
	{
		Assert::exception(
			fn() => $this->tessa->render(Type::Unknown),
			AssetTypeException::class,
			'Type of "%a%" is not supported %A?%',
		);

		Assert::exception(
			fn() => $this->tessa->render('unknown'),
			AssetTypeException::class,
			'Type of "%a%" is not supported %A?%',
		);
	}
}

(new TessaRendererTest)->run();
