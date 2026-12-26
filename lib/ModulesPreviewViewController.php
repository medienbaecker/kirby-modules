<?php

namespace Medienbaecker\Modules;

use Kirby\Panel\Controller\View\PreviewViewController;

class ModulesPreviewViewController extends PreviewViewController
{
  // Without the modules field, the preview only knows the page's own
  // changes. Sets the marker the field uses (see dirtyParent).
  public function props(): array
  {
    $props = parent::props();

    if (ModuleChangesCascade::hasPendingBelow($this->model)) {
      foreach (ModulesField::names($this->model) as $name) {
        $props['versions']['changes']->{'_modulesChanged_' . $name} = 'true';
      }
    }

    return $props;
  }
}
