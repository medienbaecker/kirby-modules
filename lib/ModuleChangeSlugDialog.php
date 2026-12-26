<?php

namespace Medienbaecker\Modules;

use Kirby\Exception\DuplicateException;
use Kirby\Toolkit\Str;

class ModuleChangeSlugDialog extends ModuleDialog
{
  public function load(): array
  {
    return [
      'component' => 'k-form-dialog',
      'props' => [
        'fields' => [
          'slug' => [
            'type' => 'slug',
            'label' => t('modules.create.anchor'),
            'required' => true,
            'before' => '#',
            'icon' => false,
          ]
        ],
        'value' => [
          'slug' => $this->module->slug(),
        ],
        'submitButton' => t('change'),
      ]
    ];
  }

  public function submit(): array
  {
    $slug = Str::slug((string) kirby()->request()->body()->get('slug'));

    $module = $this->module;

    // Kirby saves a translation even when the slug stays the same
    if ($slug !== $module->slug()) {
      if (ModuleRegistry::uniqueSlug($module->parent()->id(), $slug, except: $module) !== $slug) {
        throw new DuplicateException(tt('modules.changeAnchor.duplicate', ['anchor' => $slug]));
      }
      $module = $module->changeSlug($slug);
    }

    return ['event' => ['page.changeSlug', 'model.update'], 'id' => $module->id()];
  }
}
