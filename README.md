# Kirby Modules

Modular page building for [Kirby](https://getkirby.com/). Every module is a regular page with its own blueprint and snippet, edited inline on the parent page.

<img width="1132" height="802" alt="Screenshot of the modules field with two modules: a hero module whose card title shows its headline, and a selected text module with its toolbar" src=".github/screenshot.webp" />

- Edit module fields inline on the parent page with a blocks-like UI
- Signed previews for hidden modules
- Great performance with large numbers of modules
- Robust multilanguage behaviour
- Automatic container page creation, separating modules from regular subpages
- Multiple modules fields per page
- Sensible defaults in module blueprints

## Installation

| Plugin version | Kirby version | PHP version |
| -------------- | ------------- | ----------- |
| 6.x            | 6             | 8.3 – 8.5   |
| 5.x            | 5             | 8.2+        |

Upgrading from Kirby 5? See [Upgrading to Kirby 6](#upgrading-to-kirby-6).

```
composer require medienbaecker/kirby-modules
```

Or download this repository and put it into `site/plugins/modules`.

## Quick Start

> Prefer to see everything wired up? The [moduleskit](https://github.com/medienbaecker/moduleskit) is a small, ready-to-run example site.

**1. Add a modules field** to a page blueprint:

```yml
# site/blueprints/pages/default.yml
title: Default Page
fields:
  modules:
    type: modules
```

**2. Create a module type** with a blueprint for its fields and a snippet for its HTML:

```yml
# site/blueprints/modules/text.yml
title: Text
fields:
  textarea:
    label: Text
```

```php
// site/snippets/modules/text.php
<div id="<?= $module->slug() ?>">
  <?= $module->textarea()->kt() ?>
</div>
```

Or create both files in one go using the built-in [CLI](https://github.com/getkirby/cli) command:

```bash
kirby make:module text
```

**3. Render the modules** in your template:

```php
// site/templates/default.php
<?= $page->modules() ?>
```

New modules start [hidden](#visibility). Click "Hidden" on the card to show them on the website.

## How It Works

A module is a regular page, set apart only by living inside a modules container. That way pages can act as modules without sacrificing regular subpages:

```
Page
├── Subpage A
├── Subpage B
└── Modules
    ├── Module A
    └── Module B
```

The container is created automatically and stays out of the way. Editors only ever see the modules field on the parent page. Because modules are pages, everything you know about pages applies: module blueprints support the full Kirby blueprint layout, including [columns](https://getkirby.com/docs/guide/blueprints/layout#columns) and [sections](https://getkirby.com/docs/guide/blueprints/layout#sections), and modules can have their own files, translations and models.

### Naming

A module type is defined by two files sharing one name:

- `site/blueprints/modules/text.yml` for the fields
- `site/snippets/modules/text.php` for the HTML

Internally, the module page's template gets a prefix: a `text` module is a page with the template `module.text`. You don't need to remember which form goes where: every plugin option (`templates`, `templatesIgnore`, `default`) accepts both `text` and `module.text`.

## Editing in the Panel

Modules are edited inline on the parent page: expand or collapse them, sort them by dragging or with the keyboard, and use the toolbar on each card to edit, preview, duplicate, add or delete.

### Visibility

Each module's visibility can be toggled with a single click on its card. Hidden modules stay in place, keeping their sort position and any inline edits, but the frontend skips over them when rendering. The card shows a striped background while a module is hidden. Changes have to be saved before a hidden module can be shown.

<img width="1132" height="188" alt="Screenshot of two module cards, one marked Visible and one marked Hidden with a striped background" src=".github/visibility.webp" />

New modules are created hidden, so editors can prepare content before it goes live. Set `autopublish: true` to create them visible instead. The setting closest to a module wins, so you can turn it on for a single type or one field even when everything else stays hidden:

```yml
# site/blueprints/modules/hero.yml
autopublish: true
```

```yml
# site/blueprints/pages/home.yml
fields:
  hero:
    type: modules
    autopublish: true
```

Or set it in your [config](#config-options) to apply site-wide.

On multi-language sites, a module is shown or hidden in all languages at once. Set `visibilityPerLanguage: true` to let editors do it for each language:

```yml
# site/blueprints/pages/home.yml
fields:
  hero:
    type: modules
    visibilityPerLanguage: true
```

The button on the card then only affects the language you're editing, including the default language. New modules start hidden in all languages, or visible in all of them with `autopublish`. Each language then shows and hides them on its own. Without a translation, a language shows the content of the default language. A language you add to the site later shows every module that is visible in at least one language. Like `autopublish`, it can also be set in your [config](#config-options), and the field wins.

Every module card has a preview button. Visible modules link to the module's anchor on the live page. Hidden modules get a signed preview URL (token + `_module` query param) instead, so authors can verify them on the live URL without a Panel login, as long as the page itself is published. This link also shows unsaved changes.

### Anchors

A module's slug doubles as its anchor. Use it as the element ID in your snippet:

```php
<div id="<?= $module->slug() ?>">
```

The anchor is always visible on the module card (e.g. `#text`) and can be changed by clicking it, or via "Change anchor" in the toolbar's dropdown. New anchors are unique across all modules fields of a page.

### Labels

Every module shows its type's, or rather its blueprint's `title`. The `label` option in the module blueprint can be used to overwrite this with a field:

```yml
# site/blueprints/modules/text.yml
title: Text
label: "{{ module.headline }}"
fields:
  headline:
    type: text
```

<img width="1132" height="200" alt="Screenshot of a module whose card title reads Modular page building, the same value as its Headline field" src=".github/label.webp" />

It's a [query](https://getkirby.com/docs/guide/blueprints/query-language) resolved from the module's fields and refreshed on every save, so a text module shows its current headline. An empty result falls back to the title.

`$module->title()` returns the label as plain text, without anything in `<small>` (unless that's all there is). Escape it in your templates like any other field: `$module->title()->escape()`.

To give a brand-new module a meaningful label right away, also ask for that field in the [create dialog](#customizing-the-create-dialog).

Labels may contain HTML, just make sure you're using `{< >}` when the HTML comes from a query:

```yml
# site/blueprints/modules/hero.yml
title: Hero
label: "{< module.heading >} <small>{{ module.subtitle }}</small>"
fields:
  heading:
    type: writer
  subtitle:
    type: text
```

Add your own styles in your [Panel CSS](https://getkirby.com/docs/reference/system/options/panel#custom-panel-css) to style it:

```css
.k-module-name small {
  display: block;
  color: var(--color-text-dimmed);
}
```

### Changing types

"Change type" in the toolbar's dropdown switches a module to another type. Fields keep their content when the new blueprint has a field with the same name and type.

### Moving modules

Drag a module to another modules field on the same page. To move it to another page, use "Move" in the toolbar's dropdown and pick the page. Pages without a modules field that takes the module's type are greyed out. When the page has several such fields, the dialog asks which one.

### Customizing the create dialog

By default the create dialog asks for the module's type (when there's more than one) and its [anchor](#anchors), nothing more. Add a `create` block to a module blueprint, like [Kirby's page creation dialog](https://getkirby.com/docs/reference/panel/blueprints/page#page-creation-dialog), to ask for fields up front or fill the anchor automatically.

#### Asking for fields up front

List the fields you want in the dialog under `create.fields`, in the order they should appear:

```yml
# site/blueprints/modules/text.yml
title: Text
create:
  fields:
    - headline
fields:
  headline:
    type: text
  text:
    type: textarea
```

<img width="1132" height="584" alt="Screenshot of the module create dialog with a Headline field added below the anchor" src=".github/create-fields.webp" />

Use it for the things worth setting before the module exists; everything else is edited inline afterwards. Only fields that fit in a dialog work here: text, number, select, date, toggle, link and the like. A textarea, blocks or structure field (or the reserved name `title`) can't be shown and raises an error. That's why the example asks only for the `headline`; the `text` body is a textarea, so you fill it in inline. A module with a `required` field that is neither listed here nor has a `default` can still be created, but it starts hidden, even with `autopublish`, and can only be made visible once the field is filled in.

#### Filling the anchor automatically

By default the editor types the anchor. Set `create.anchor` and they don't: a query fills it from the content, or `false` builds one from the type name.

```yml
create:
  anchor: "{{ module.headline }}"
```

It uses the same query syntax as [`label`](#labels), and the result is always made unique (`#intro`, `#intro-2` and so on). For a date or time field, format it in the query, for example `{{ module.date.toDate('Y') }}`.

When the anchor is filled this way and the type asks for no `create.fields`, there's nothing left to fill in, so the dialog is skipped and the module is created right away (following the [autopublish](#config-options) rules). With multiple module types the picker still appears.

### Preview images

Add preview images to make the create and change-type dialogs show a visual grid instead of a dropdown. Drop images into `assets/module-previews/`, named after the module, for example `text.png` for the `text` module. Any image format works; a 16:9 ratio looks best.

<img width="1132" height="636" alt="Screenshot of the module create dialog with 5 module types, 4 with preview images and one falling back to an icon" src=".github/create.webp" />

Types without a matching image fall back to their blueprint `icon`. If no type has a preview image (and you don't use groups), the dialogs keep the plain dropdown. With a single module type there's nothing to pick, so no picker appears and the dialog goes straight to the fields.

### Grouping types

Once you have a lot of module types, the picker can get pretty long. Fear not, similar to the [blocks field](https://getkirby.com/docs/reference/panel/fields/blocks) you can group them:

```yml
# site/blueprints/pages/default.yml
fields:
  modules:
    type: modules
    templates:
      content:
        label: Content
        type: group
        templates:
          - text
          - quote
      media:
        label: Media
        type: group
        open: false
        templates:
          - hero
          - images
```

<img width="1132" height="744" alt="Screenshot of the module create dialog with module types grouped under Content and Media headings" src=".github/groups.webp" />

Each group takes a `label` and the `templates` belonging to it. You can also set `open: false` to have it collapsed initially.

### Concurrent editing

Module edits are unsaved changes, published with the page's own Save button. While someone has unsaved module edits, the whole page is locked for everyone else, using Kirby's native lock: they see who is editing and all fields and modules become read-only.

<img width="1132" height="349" alt="Screenshot of a page locked by another editor, their email in a red lock badge above greyed-out modules" src=".github/lock.webp" />

Kirby releases a lock 10 minutes after the last edit. If someone leaves without saving, their changes wait for the next editor, and the page header names who made them, just like on any other page. Saving publishes them, discarding removes them.

## Field Options

| Option            | Type     | Description                                                                                                    |
| ----------------- | -------- | -------------------------------------------------------------------------------------------------------------- |
| `default`         | `string` | Pre-selected module type in the create dialog                                                                  |
| `templates`       | `array`  | Manually define available types instead of all, optionally sorted into [groups](#grouping-types)               |
| `templatesIgnore` | `array`  | Hide specific module types                                                                                     |
| `min`             | `int`    | Minimum number of modules                                                                                      |
| `max`             | `int`    | Maximum number of modules                                                                                      |
| `sortable`        | `bool`   | Set to `false` to disable manual sorting                                                                       |
| `label`           | `string` | Field label (default: the field name, e.g. "Modules")                                                          |
| `empty`           | `string` | Empty state text                                                                                               |
| `autopublish`     | `bool`   | Override the global [`autopublish`](#config-options) for this field (a module's own `autopublish` flag wins)   |
| `visibilityPerLanguage` | `bool` | Override the global [`visibilityPerLanguage`](#config-options) for this field                         |
| `layout`          | `string` | Set a `data-layout` value on the list for [custom layouts](#custom-layouts) styled in Panel CSS                |

Type names work with or without the `module.` prefix.

### Multiple fields

Each field's name (the YAML key) becomes its container's slug (`side_bar` becomes `side-bar`), so a page can have several independent module areas:

```yml
fields:
  modules:
    type: modules
    default: text
  sidebar:
    type: modules
    templates:
      - cta
      - newsletter
```

```php
// Default container for the field called `modules`
<?= $page->modules() ?>

// Secondary container for the field called `sidebar`
<?= $page->modules('sidebar') ?>
```

### Custom layouts

Modules render as cards, but the layout is yours. Set `layout` on a field and the plugin puts that value on a `data-layout` attribute on the list, so you can style it in your [Panel CSS](https://getkirby.com/docs/reference/system/options/panel#custom-panel-css):

```yml
fields:
  modules:
    type: modules
    layout: grid
```

```css
.k-modules-list[data-layout~="grid"] {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: var(--spacing-2);
}
```

<img width="1132" height="188" alt="Screenshot of a modules field laid out in two columns, four collapsed modules in a 2x2 grid" src=".github/layout.webp" />

For smaller tweaks there's `--module-gap` and `--module-row` (the header row height); target any `.k-module` class to go further.

You can combine layouts too: `layout: grid dense` matches both `[data-layout~="grid"]` and `[data-layout~="dense"]`.

## Rendering

`$page->modules()` returns the visible modules as a collection; echoing it renders every module's snippet:

```php
<?= $page->modules() ?>
```

`renderModules()` does the same and can pass extra variables into every snippet:

```php
<?php $page->renderModules(['theme' => 'dark']) ?>

// or for a named container:
<?php $page->renderModules('sidebar', ['theme' => 'dark']) ?>
```

Inside a snippet, `$module` is the module page and `$page` is the parent page. Variables from [controllers](https://getkirby.com/docs/guide/templates/controllers) are also available.

Modules also work on the site itself: add a modules field to `site.yml` and use `$site->modules()` in your templates.

The same method works on a page collection: `$pages->modules()` merges the modules of every page into one collection, so `page('blog')->children()->modules()` gets them all at once.

## Template Methods

| Method                          | Description                                                  |
| ------------------------------- | ------------------------------------------------------------ |
| `$page->modules()`              | All visible modules (default container)                      |
| `$page->modules('sidebar')`     | Modules from a named container                               |
| `$page->modules('modules', 'de')` | Modules visible in a specific language                     |
| `$pages->modules()`             | Merge modules from every page in a collection                |
| `$page->renderModules($params)` | Render all modules, optionally passing variables             |
| `$page->createModule($props)`   | Create a module from code                                    |
| `$page->hasModules()`           | Page has a modules field                                     |
| `$page->isModule()`             | Page is a module                                             |
| `$module->isHidden()`           | Module is hidden in the current language, or the given one   |
| `$page->filePool()`             | Files for blueprint queries (host page if module, else self) |
| `$module->moduleId()`           | CSS BEM class (e.g. `module--text`)                          |
| `$module->moduleName()`         | Blueprint title                                              |

## Advanced

### File pools

By default, a files field in a module sees only that module's own files. That's okay if you want to add a files section to the module, too. Most of the time, however, you want to use the (grand)parent page's file pool.

The `filePool` method resolves to the right files collection regardless of where it's called:

- On a **module**, returns the host page's files (the module's grandparent: the page that owns the modules container).
- On any other page, the page's own files.
- On the site or a user, that model's own files.
- On a file, the same as on the page, site or user it belongs to.

Use it as the `query` of any files field that should follow this rule:

```yml
type: files
query: model.filePool
uploads:
  parent: model.filePool.parent
```

To access the page of the file pool, you can use `model.filePool.parent`, as shown in the `uploads` option.

### Custom models

Override the model for _all_ module types via config:

```php
// site/config/config.php
'medienbaecker.modules.model' => CustomModulePage::class,
```

```php
// site/models/custom-module.php
class CustomModulePage extends Medienbaecker\Modules\ModulePage {
  // your methods
}
```

Or override a _single_ module type via `site/models/` (as you would with any regular page):

```php
// site/models/module.text.php
class ModuletextPage extends Medienbaecker\Modules\ModulePage {
  // your methods
}
```

### Virtual modules

`Module::factory()` mirrors Kirby's `Block::factory()`: it creates a module from code and renders it with its regular snippet.

```php
use Medienbaecker\Modules\Module;

echo Module::factory([
  'type' => 'text',
  'content' => [
    'textarea' => 'Hello from code'
  ]
])->toHtml();
```

`Modules::factory()` is the plural equivalent (like `Blocks::factory()`) and renders when echoed:

```php
use Medienbaecker\Modules\Modules;

echo Modules::factory([
  ['type' => 'text', 'content' => ['textarea' => 'One']],
  ['type' => 'text', 'content' => ['textarea' => 'Two']],
]);
```

Inside the snippets, `$module` works as usual and `$page` is the current page. Virtual modules are render-only: they don't appear in the Panel.

### Creating modules from code

While `Module::factory()` is render-only, `$page->createModule()` creates a real module, stored on disk and editable in the Panel. Useful for imports, seeding and migrations:

```php
$page->createModule([
  'type' => 'text',
  'content' => [
    'textarea' => 'Imported text'
  ]
]);
```

The container is created when missing and the slug defaults to the blueprint's `title` (`text`, `text-2`, …). Like in the Panel, new modules respect the [`autopublish` option](#config-options), so they are created hidden by default. The method returns the created module.

The second argument targets a named container:

```php
$page->createModule($props, 'sidebar');
```

The default slug is unique across all containers of the page, so this module becomes `text-2` when there is a `text` in another one.

### Panel events

Other Panel plugins can work with module values through `panel.events`, without overriding any Kirby component. The modules field emits:

- `modules.load` when a module's fields are ready, again after publishing, discarding, reloading the view, changing the language or the type
- `modules.input` when an editor changes a module's values

Both events carry the field name, the host page and the module:

```js
panel.events.on("modules.load", ({ field, parent, id, api, template, values, columns }) => {
  // field: "modules", parent: "pages/home", id: "home/modules/intro",
  // api: "pages/home+modules+intro", columns: [{ width, fields }]
});
```

`modules.input` carries the same, minus `columns`.

To set values from outside, emit an event with the module's `api` and only the fields that change:

```js
// Applies the values and saves them, like panel.content.update()
panel.events.emit("modules.update", { api: "pages/home+modules+intro", values: { headline: "Hello" } });

// Applies the values without saving them, like panel.content.merge()
panel.events.emit("modules.merge", { api: "pages/home+modules+intro", values: { headline: "Hello" } });
```

Either way the page becomes dirty and its Save button publishes the module. Modules whose fields haven't loaded yet ignore both events.

When a page's changes were published somewhere else, for example by another editor's Panel, tell the modules fields so they drop their unsaved state:

```js
panel.events.emit("modules.published", { parent: "pages/home" });
```

### Config options

```php
// site/config/config.php
return [
  // Create new modules visible instead of hidden (default: false)
  'medienbaecker.modules.autopublish' => true,

  // Show and hide modules in each language separately (default: false)
  'medienbaecker.modules.visibilityPerLanguage' => true,

  // Override the page model for all module types
  'medienbaecker.modules.model' => CustomModulePage::class,
];
```

## Upgrading to Kirby 6

Version 6 of the plugin requires Kirby 6 and PHP 8.3+.

Kirby 6 replaced sections with fields. Blueprints still accept sections and convert them to fields, so a `type: modules` section keeps working without changes. You can also add it to `fields` like any other field:

```yml
fields:
  modules:
    type: modules
```

What changed:

- Without a `label`, the label falls back to the field name like any Kirby field (`sidebar` shows "Sidebar"). It is no longer translated to "Modules".
- `$module->ownerSection()` is now `$module->ownerField()` and returns the `Medienbaecker\Modules\ModulesField`. To find the modules fields of a page, use `ModulesField::names($page)` or `ModulesField::for($page, 'modules')`.
- The Panel component is now `k-modules-field` (formerly `k-modules-section`). Update custom Panel CSS that targets `.k-modules-section`.
- The create dialog belongs to the field now (`pages/…/fields/{name}/create`) instead of the global `modules/create` dialog.

## Licensing

Kirby Modules is a commercial plugin. You can use it for free on local environments but using it in production requires a valid licence. You can pay what you want, the suggested price being 99€ per project. Feel free to choose "0" when working on a purposeful project ❤️

[Buy a licence](https://medienbaecker.com/plugins/modules)

## Credits

The visual type picker was inspired by [Juno](https://juno-hamburg.com)'s [Visual Block Selector](https://github.com/junohamburg/kirby-visual-block-selector).
