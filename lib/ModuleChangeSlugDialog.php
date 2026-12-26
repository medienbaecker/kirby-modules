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

    // Older content can share an anchor between fields, keeping it is fine
    if (
      $slug !== $this->module->slug() &&
      ModuleRegistry::uniqueSlug($this->module->parent()->id(), $slug, except: $this->module) !== $slug
    ) {
      throw new DuplicateException(tt('modules.changeAnchor.duplicate', ['anchor' => $slug]));
    }

    $module = $this->module->changeSlug($slug);

    return ['event' => ['page.changeSlug', 'model.update'], 'id' => $module->id()];
  }
}
