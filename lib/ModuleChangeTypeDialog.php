<?php

namespace Medienbaecker\Modules;

use Kirby\Exception\InvalidArgumentException;

class ModuleChangeTypeDialog extends ModuleDialog
{
  public function load(): array
  {
    // Source the list from the module's owning `modules` field so the order
    // and allowed types match the create dialog exactly (same field, same
    // `default`/`templates`/`templatesIgnore`). Fall back to the page's
    // changeTemplate option, then the registry, for edge/recovery cases.
    $blueprints = $this->allowedBlueprints();
    if (empty($blueprints)) {
      foreach (ModuleRegistry::load()['blueprints'] as $name => $props) {
        if (!str_starts_with($name, 'pages/module.')) continue;
        $blueprints[] = [
          'name'  => str_replace('pages/', '', $name),
          'title' => $props['title'] ?? ucfirst(str_replace('pages/module.', '', $name)),
        ];
      }
    }

    $types = [];
    foreach ($blueprints as $blueprint) {
      $types[] = [
        'name'  => $blueprint['name'],
        'title' => $blueprint['title'],
        ...ModuleRegistry::typeVisuals($blueprint['name']),
      ];
    }

    // If the current type isn't in the list (blueprint deleted, or the field
    // doesn't allow it), prepend it as a disabled card so the grid still shows
    // what the module currently is and the dialog has a valid current value.
    $currentName = $this->module->intendedTemplate()->name();
    if (!in_array($currentName, array_column($types, 'name'), true)) {
      $currentProps = ModuleRegistry::load()['blueprints']['pages/' . $currentName] ?? null;
      array_unshift($types, [
        'name'     => $currentName,
        'title'    => $currentProps['title'] ?? t('modules.missingTemplate') . ' (' . $currentName . ')',
        ...ModuleRegistry::typeVisuals($currentName),
        'icon'     => $currentProps['icon'] ?? 'alert',
        'disabled' => true,
      ]);
    }

    return [
      'component' => 'k-module-change-type-dialog',
      'props' => [
        'blueprints' => $types,
        'groups' => ModulesField::forModule($this->module)?->templateGroups(),
        'value' => [
          'template' => $currentName
        ],
        'submitButton' => t('change'),
      ]
    ];
  }

  public function submit(): array
  {
    ModuleSectionRoutes::ensureModuleAndHostUnlocked($this->module);

    $target = $this->validateTarget(
      (string) kirby()->request()->body()->get('template')
    );

    if (count($this->module->blueprints()) > 0) {
      $module = $this->module->changeTemplate($target);
    } else {
      // Missing-blueprint fallback: the changeTemplate guard would reject the
      // change because $this->module->blueprints() is empty. Rename files directly.
      $this->module->guards()->ensureAvailable('update');
      kirby()->impersonate('kirby', fn() => self::renameTemplateFiles(
        $this->module->root(),
        $this->module->intendedTemplate()->name(),
        $target
      ));
      $module = kirby()->page($this->module->id());
    }

    if ($module) {
      ModuleSectionRoutes::reconcileVisibility($module);
    }

    return ['event' => ['page.changeTemplate', 'model.update']];
  }

  // Modules without a blueprint are plain pages, whose blueprints()
  // knows nothing about the owning modules field
  private function allowedBlueprints(): array
  {
    return ModulesField::forModule($this->module)?->blueprints()
      ?? $this->module->blueprints();
  }

  private function validateTarget(string $target): string
  {
    $allowed = array_column($this->allowedBlueprints(), 'name');

    if (!ModuleRegistry::hasBlueprint($target) || !in_array($target, $allowed, true)) {
      throw new InvalidArgumentException('Invalid module type');
    }

    return $target;
  }

  // Rename `module.<from>[.<lang>].txt` → `module.<to>[.<lang>].txt`
  // across a page root and its _changes/ subdir.
  private static function renameTemplateFiles(string $root, string $from, string $to): void
  {
    $extension = '.' . kirby()->contentExtension();
    $pattern = '#^' . preg_quote($from) . '(\..+)?' . preg_quote($extension) . '$#';
    foreach ([$root, $root . '/_changes'] as $dir) {
      if (!is_dir($dir)) continue;
      foreach (scandir($dir) as $file) {
        if (preg_match($pattern, $file, $m)) {
          rename($dir . '/' . $file, $dir . '/' . $to . ($m[1] ?? '') . $extension);
        }
      }
    }
  }
}
