<?php

namespace Medienbaecker\Modules;

use Kirby\Cms\Page;
use Kirby\Toolkit\Html;
use Kirby\Toolkit\I18n;

class ModuleSectionItem
{
  public static function for(Page $child): array
  {
    $templateName = $child->intendedTemplate()->name();
    $hasTemplate = ModuleRegistry::hasBlueprint($templateName);
    $blueprint = $hasTemplate ? $child->blueprint() : null;

    return [
      'id'                => $child->id(),
      'slug'              => $child->slug(),
      'template'          => $templateName,
      'hasTemplate'       => $hasTemplate,
      // Card label = the module title (live `label` or type name); else "missing".
      'moduleName'        => $blueprint ? static::label($child) : I18n::translate('modules.missingTemplate'),
      'icon'              => $blueprint ? $blueprint->icon() : 'alert',
      'hidden'            => $child->isHidden(),
      'canHideEverywhere' => ModuleSectionRoutes::hasVisibilityPerLanguage($child) && !ModuleSectionRoutes::isHiddenEverywhere($child),
      'hasFields'         => $blueprint && !empty($blueprint->fields()),
      'hasPendingChanges' => $child->hasPendingChangesDeep(),
      'tabs'              => $blueprint ? $blueprint->tabs()->toButtonsProps() : [],
      'link'              => $child->panel()->url(),
      'permissions'       => self::permissions($child, $hasTemplate),
      'isLocked'          => $child->lock()?->isLocked() ?? false,
      'previewUrl'        => self::previewUrl($child),
    ];
  }

  public static function label(Page $child): string
  {
    $title = $child->title()->value();
    $label = $child instanceof ModulePage ? $child->labelHtml() : null;

    // A custom model can change the title
    return $label !== null && Html::decode($label) === $title ? $label : Html::encode($title);
  }

  private static function permissions(Page $child, bool $hasTemplate): array
  {
    $options = $child->panel()->options(['preview']);
    $options['move'] = ModuleSectionRoutes::canMove($child);
    $options['visibility'] = ModuleSectionRoutes::canToggleVisibility($child);
    $options['hideEverywhere'] = ModuleSectionRoutes::canHideEverywhere($child);

    // Kirby disables changeTemplate without a blueprint, but changing
    // the type is the way to recover such a module
    if ($hasTemplate === false) {
      $options['changeTemplate'] = $options['update'] === true
        && !empty(ModulesField::forModule($child)?->blueprints());
    }

    return $options;
  }

  private static function previewUrl(Page $child): ?string
  {
    if ($child->isHidden()) {
      return $child->previewUrl();
    }
    $host = $child instanceof ModulePage ? $child->hostPage() : $child->parent()?->parentModel();
    return $host ? $host->url() . '#' . $child->slug() : null;
  }
}
