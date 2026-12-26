<?php

namespace Medienbaecker\Modules;

use Kirby\Blueprint\Blueprint;
use Kirby\Cms\Page;
use Kirby\Data\Data;
use Kirby\Exception\Exception;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Filesystem\Dir;
use Kirby\Filesystem\F;
use Kirby\Toolkit\I18n;
use Kirby\Toolkit\Str;

class ModuleRegistry
{
  private static ?array $cache = null;
  private static ?array $previews = null;

  public static function load(): array
  {
    if (self::$cache !== null) {
      return self::$cache;
    }

    $registry = ['blueprints' => [], 'templates' => [], 'snippets' => [], 'pageModels' => []];

    $modulesFolder = kirby()->root('site') . '/modules';

    foreach (Dir::dirs($modulesFolder) as $folder) {
      $blueprintPath = $modulesFolder . '/' . $folder . '/' . $folder . '.yml';
      $templatePath = $modulesFolder . '/' . $folder . '/' . $folder . '.php';
      $registry = static::add($registry, $folder, $blueprintPath, $templatePath);
    }

    $moduleBlueprintsFolder = kirby()->root('blueprints') . '/modules';
    $moduleTemplatesFolder = kirby()->root('snippets') . '/modules';
    foreach (Dir::files($moduleBlueprintsFolder) as $file) {
      $filename = F::name($file);
      $blueprintPath = $moduleBlueprintsFolder . '/' . $filename . '.yml';
      $templatePath = $moduleTemplatesFolder . '/' . $filename . '.php';
      $registry = static::add($registry, $filename, $blueprintPath, $templatePath);
    }

    $blueprintNames = array_map(
      fn($name) => str_replace('pages/', '', $name),
      array_keys($registry['blueprints'])
    );

    $registry['blueprints']['pages/modules'] = [
      'title' => 'Modules',
      'image' => [
        'query' => false,
      ],
      'icon' => 'modules',
      'options' => [
        'changeSlug' => false,
        'changeStatus' => false,
        'changeTemplate' => false,
      ],
      'sections' => [
        'pages' => [
          'templates' => $blueprintNames
        ]
      ],
    ];

    $registry['pageModels']['modules'] = ModulesPage::class;

    self::$cache = $registry;
    return $registry;
  }

  public static function hasBlueprint(string $template): bool
  {
    return isset(self::load()['blueprints']['pages/' . $template]);
  }

  // Full names of all registered module types, e.g. ['module.text']
  public static function moduleTemplates(): array
  {
    return array_values(array_map(
      fn(string $name) => substr($name, strlen('pages/')),
      array_filter(
        array_keys(self::load()['blueprints']),
        fn(string $name) => str_starts_with($name, 'pages/module.')
      )
    ));
  }

  // Maps a module's short name to a preview image URL by scanning
  // assets/module-previews (e.g. text.png → module type 'text').
  public static function previewImages(): array
  {
    if (self::$previews !== null) {
      return self::$previews;
    }

    $kirby = kirby();
    $path = $kirby->root('assets') . '/module-previews';
    if (!is_dir($path)) {
      return self::$previews = [];
    }

    $relative = str_replace($kirby->root('index') . '/', '', $kirby->root('assets'));
    $previews = [];
    foreach (Dir::files($path) as $file) {
      $asset = asset($relative . '/module-previews/' . $file);
      $previews[$asset->name()] = $asset->url();
    }
    return self::$previews = $previews;
  }

  // Preview image URL + icon for a module template (e.g. 'module.text'),
  // used to decorate the type cards in the create/change-type dialogs.
  public static function typeVisuals(string $template): array
  {
    $shortName = str_replace('module.', '', $template);
    $blueprint = Blueprint::extend('pages/' . $template);
    return [
      'preview' => self::previewImages()[$shortName] ?? null,
      'icon'    => $blueprint['icon'] ?? 'box',
    ];
  }

  // Mirrors Kirby\Cms\Fieldsets::createFieldsets(): a `templates` list holds
  // type names, and a `type: group` entry holds its own nested `templates`.
  // Returns the flattened type names plus the groups that arrange them.
  public static function parseTemplates(array $templates): array
  {
    $names  = [];
    $groups = [];

    foreach ($templates as $key => $entry) {
      if (is_int($key) === true && is_string($entry) === true) {
        $key   = $entry;
        $entry = true;
      }

      if ($entry === false) {
        continue;
      }

      if (is_array($entry) === true) {
        // unlike a blocks fieldset, a module type is always its own blueprint
        // file, so an entry that is not a group has nothing to contribute
        if (($entry['type'] ?? null) !== 'group') {
          continue;
        }

        $result = self::parseTemplates($entry['templates'] ?? []);

        if ($result['templates'] === []) {
          continue;
        }

        $names  = [...$names, ...$result['templates']];
        $label  = $entry['label'] ?? Str::label($key);
        $groups[$key] = [
          'label'     => I18n::translate($label, $label),
          'open'      => $entry['open'] ?? true,
          'templates' => $result['templates'],
        ];
        continue;
      }

      if ($entry !== true) {
        continue;
      }

      $names[] = self::qualify((string) $key);
    }

    return [
      'templates' => array_values(array_unique($names)),
      'groups'    => $groups,
    ];
  }

  // 'text' and 'module.text' are interchangeable in all plugin options;
  // this returns the full template name.
  public static function qualify(string $name): string
  {
    return Str::startsWith($name, 'module.') ? $name : 'module.' . $name;
  }

  // Like qualify(), but for creating modules: throws when the type is
  // missing or has no blueprint.
  public static function template(?string $type): string
  {
    if (!$type) {
      throw new InvalidArgumentException('Module type is required');
    }

    $template = self::qualify($type);
    if (!self::hasBlueprint($template)) {
      throw new InvalidArgumentException('Unknown module type "' . $type . '"');
    }

    return $template;
  }

  public static function add(array $registry, string $name, string $blueprintPath, string $snippetPath): array
  {
    $name = self::qualify($name);

    if (isset($registry['blueprints']['pages/' . $name]) || !F::exists($blueprintPath)) {
      return $registry;
    }

    $shortName = str_replace('module.', '', $name);

    $registry['blueprints']['pages/' . $name] = fn() => static::readBlueprint($blueprintPath);
    $registry['templates'][$name] = $snippetPath;
    $registry['snippets']['modules/' . $shortName] = $snippetPath;
    $model = option('medienbaecker.modules.model', ModulePage::class);
    if ($model === 'ModulePage') $model = ModulePage::class;
    $registry['pageModels'][$name] = $model;

    return $registry;
  }

  private static function readBlueprint(string $path): array
  {
    $defaults = [
      'options' => ['changeStatus' => false, 'changeTitle' => false],
      'navigation' => ['status' => 'all', 'template' => 'all'],
      'buttons' => ['open', 'preview', '-', 'settings', 'languages', 'modules.visibility'],
    ];

    try {
      $blueprintArray = array_merge($defaults, Blueprint::extend(Data::read($path)));
    } catch (\Exception $e) {
      throw new Exception(
        message: 'The blueprint "' . $path . '" could not be loaded: ' . $e->getMessage(),
        previous: $e
      );
    }

    if (is_array($blueprintArray['options'])) {
      $blueprintArray['options'] += $defaults['options'];
    }

    // draft, not listed: listing validates the full form and blocks types
    // whose validators the dialog can't satisfy (e.g. min on a structure)
    $create = $blueprintArray['create'] ?? null;
    $create = is_array($create) ? $create : [];
    $blueprintArray['create'] = array_merge($create, [
      'status'   => 'draft',
      'redirect' => false,
    ]);

    return $blueprintArray;
  }

  // e.g. 'zitat', 'zitat-2', 'zitat-3'
  public static function generateSlug(string $parentId, string $template): ?string
  {
    $shortName = str_replace('module.', '', $template);
    $title = Blueprint::extend('pages/' . $template)['title'] ?? $shortName;
    return self::uniqueSlug($parentId, Str::slug(I18n::translate($title, $title, kirby()->defaultLanguage()?->code())));
  }

  // Base on the source slug so #anchor duplicates as #anchor-2. The trailing
  // -N is stripped first so #anchor-2 yields #anchor-3, not #anchor-2-2.
  public static function duplicateSlug(string $parentId, string $sourceSlug): ?string
  {
    return self::uniqueSlug($parentId, preg_replace('/-\d+$/', '', $sourceSlug));
  }

  // The move renames before it relocates, so the slug has to be free in both containers.
  public static function moveSlug(Page $module, Page $container): string
  {
    $reserved = $module->parent()->childrenAndDrafts()
      ->filter(fn($sibling) => $sibling->id() !== $module->id())
      ->values(fn($sibling) => $sibling->uid());

    return self::uniqueSlug($container->id(), $module->uid(), $reserved, $module) ?? $module->uid();
  }

  public static function uniqueSlug(string $parentId, string $slug, array $reserved = [], ?Page $except = null): ?string
  {
    $parentId = str_replace('+', '/', $parentId);
    $parentId = preg_replace('#^pages/#', '', $parentId);

    if (!$parent = kirby()->page($parentId)) {
      return null;
    }

    // Match the create guard, which checks the slug against drafts too.
    $siblings = $parent->childrenAndDrafts()->clone();

    // Anchors share one page, so check its other modules fields as well.
    if ($parent->isModuleContainer()) {
      foreach (($parent->parent() ?? $parent->site())->childrenAndDrafts()->filter(fn($page) => $page->isModuleContainer()) as $container) {
        $siblings = $siblings->add($container->childrenAndDrafts());
      }
    }

    if ($except) {
      $siblings = $siblings->not($except);
    }

    foreach ($siblings as $sibling) {
      $reserved[] = $sibling->uid();
      foreach (kirby()->languages()->codes() as $code) $reserved[] = $sibling->slug($code);
    }

    while (in_array($slug, $reserved, true)) {
      $slug = Str::increment($slug, '-', 2);
    }
    return $slug;
  }
}
