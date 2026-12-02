## Installation

To install latest version of `juniwalk/tessa` use [Composer](https://getcomposer.org).

```bash
composer require juniwalk/tessa
```


### Usage

Check [config.neon](tests/config.neon) from tests for more details.

```neon
extensions:
	tessa: JuniWalk\Tessa\DI\TessaExtension

tessa:
	outputDir: %wwwDir%/static
	checkLastModified: true

	default:
		defer: true
		assets:
			- %moduleDir%/font-awesome/css/font-awesome.min.css
			- %moduleDir%/jquery/dist/jquery.min.js
			- %moduleDir%/bootstrap/dist/css/bootstrap.min.css
			- %moduleDir%/bootstrap/dist/js/bootstrap.min.js
			- %moduleDir%/nette-forms/src/assets/netteForms.min.js
			- %wwwDir%/assets/style.css
			- %wwwDir%/assets/index.js

	frontend:
		extend: default
		assets: []

	backend:
		extend: default
		assets:
			- %wwwDir%/assets/admin.js

	fullcalendar:
		defer: true
		assets:
			- %moduleDir%/fullcalendar/index.global.min.js
```

Include `AssetManager` trait to get access to Tessa component.

```php
use JuniWalk\Tessa\Attributes\AssetBundle;
use JuniWalk\Tessa\Traits\AssetManager;

#[AssetBundle('frontend')]
class TessaPresenter extends Presenter
{
	use AssetManager;

	#[AssetBundle('calendar')]
	public function actionCalendar(): void {}
}
```

Then render styles and scripts in template from Presenter attributes.
Attributes on already-created child components, including nested components, are
also included. Components are processed depth-first after their parent.

```latte
<!DOCTYPE html>
<html>
<head>

	<title>Tessa example</title>
	{control tessa:css}
	{control tessa:js}

</head>
<body>

	<!-- your page content -->

</body>
</html>
```

### Lazy component assets with Latte

For Latte 3.1.11 or newer, register the optional extension:

```neon
latte:
	extensions:
		- JuniWalk\Tessa\Bridges\Latte\TessaExtension
```

Keep using `{control tessa:css}` and `{control tessa:js}` in the head. The
extension buffers the HTML template body and emits temporary placeholders for
these calls. Once the layout, includes, and component templates have rendered,
Tessa replaces the placeholders using attributes from the completed component
tree. Components remain lazy and the template is rendered only once.

Explicit bundle calls are deferred too. Assets are deduplicated in their final
HTML order, and `clearPrevious` retains its existing meaning. Nested template
engines share the same scope through the injected renderer.

This is opt-in and buffers the full page in memory. Direct renderer calls,
non-HTML templates, and snippet-mode rendering remain immediate. Deferred asset
discovery is not applied to AJAX snippet payloads or standalone block rendering.
Do not put asset calls inside persistent fragment caches: placeholders are
specific to one render, and cached component HTML does not create its components.
Template or asset-compilation errors discard the buffered output and restore
the renderer's asset history.

### Explicit bundles

Alternatively you can render specific part of bundle.

```latte
<!DOCTYPE html>
<html>
<head>

	<title>Render just fullcalendar scripts</title>
	{control tessa:js 'fullcalendar'}

</head>
<body>

	<!-- your page content -->

</body>
</html>
```
