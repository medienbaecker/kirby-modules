<?php

namespace Medienbaecker\Modules;

use Kirby\Http\Request;
use Kirby\Panel\Controller\Dialog\PageDuplicateDialogController;
use Kirby\Panel\Ui\Dialog;
use Kirby\Panel\Ui\Dialog\FormDialog;

// Kirby would change a module's title and leave its copy as a draft, and
// it would copy a page without its modules unless "Copy pages" is on.
class PageDuplicateDialog extends PageDuplicateDialogController
{
  public function fields(): array
  {
    $fields = parent::fields();

    if ($this->hasOnlyModules()) {
      unset($fields['children'], $fields['files']['width']);
    }

    return $fields;
  }

  public function load(): Dialog
  {
    if ($this->page->isModule()) {
      return new FormDialog(
        fields: [
          'slug' => [
            'type'     => 'slug',
            'label'    => $this->i18n('modules.create.anchor'),
            'required' => true,
            'before'   => '#',
            'icon'     => false,
          ]
        ],
        submitButton: $this->i18n('duplicate'),
        value: ['slug' => ModuleRegistry::duplicateSlug($this->page->parent()->id(), $this->page->slug())]
      );
    }

    return parent::load();
  }

  public function submit(): array
  {
    if ($this->page->isModule() === false) {
      if ($this->hasOnlyModules()) {
        $this->request = new Request([
          'body' => ['children' => true] + $this->request->body()->toArray()
        ]);
      }

      return parent::submit();
    }

    $field = ModulesField::forModule($this->page);
    $field->ensureRoom();

    $copy = ModuleSectionRoutes::duplicate(
      container: $field->container(),
      childId: $this->page->id(),
      slug: $this->request->get('slug')
    );

    return [
      'event'    => 'page.duplicate',
      'redirect' => $this->kirby->page($copy['id'])->panel()->url(true)
    ];
  }

  protected function hasOnlyModules(): bool
  {
    return $this->page->hasChildren() && !PageDeleteDialog::hasOtherSubpages($this->page);
  }
}
