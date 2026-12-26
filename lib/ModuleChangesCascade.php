<?php

namespace Medienbaecker\Modules;

use Generator;
use Kirby\Cms\Page;
use Kirby\Cms\Site;
use Kirby\Exception\FormValidationException;
use Kirby\Form\Form;

class ModuleChangesCascade
{
  // The modules whose changes the current user may save
  private static function descendants(Page|Site $model): Generator
  {
    foreach (ModulesField::names($model) as $name) {
      $container = ModulesField::findContainer($model, $name);
      if (!$container) continue;

      foreach ($container->children() as $child) {
        if ($child->isListable() === false) continue;
        if ($child->guards()->isAvailable('update')) yield $child;
        yield from static::descendants($child);
      }
    }
  }

  // Mirrored changes are identical, so they don't count
  public static function hasPending(Page $module, string $language = 'current'): bool
  {
    return ($module->guards()->isAvailable('update') && static::isPending($module, $language))
      || static::hasPendingBelow($module, $language);
  }

  public static function hasPendingBelow(Page|Site $model, string $language = 'current'): bool
  {
    foreach (static::descendants($model) as $page) {
      if (static::isPending($page, $language)) return true;
    }

    return false;
  }

  private static function isPending(Page $page, string $language): bool
  {
    $changes = $page->version('changes');
    return $changes->exists($language) && !$changes->isIdentical('latest', $language);
  }

  public static function validate(Page|Site $model): void
  {
    $details = [];

    foreach (static::descendants($model) as $child) {
      if ($child->isHidden()) continue;
      $changes = $child->version('changes');
      if ($changes->exists('current') === false) continue;

      $form = Form::for($child, 'current');
      $form->submit(input: $changes->content('current')->toArray());
      foreach ($form->fields()->filter('hasValue', true)->errors() as $name => $error) {
        $details[$child->id() . '/' . $name] = [
          'label'   => $child->title() . ': ' . $error['label'],
          'message' => $error['message'],
        ];
      }
    }

    if ($details !== []) {
      throw new FormValidationException(
        message: t('modules.publish.invalid'),
        details: $details
      );
    }
  }

  public static function publish(Page|Site $model): void
  {
    foreach (static::descendants($model) as $child) {
      $changes = $child->version('changes');
      if ($changes->exists('current') === false) continue;
      if ($changes->isIdentical('latest', 'current')) {
        $changes->delete('current');
      } else {
        $changes->publish(language: 'current');
      }
    }
  }

  public static function discard(Page|Site $model): void
  {
    foreach (static::descendants($model) as $child) {
      $changes = $child->version('changes');
      if ($changes->exists('current')) {
        $changes->delete('current');
      }
    }
  }
}
