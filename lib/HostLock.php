<?php

namespace Medienbaecker\Modules;

use Kirby\Cms\App;
use Kirby\Cms\Language;
use Kirby\Cms\Languages;
use Kirby\Cms\Page;
use Kirby\Cms\Site;
use Kirby\Content\LockedContentException;
use Kirby\Content\PlainTextStorage;
use Kirby\Content\VersionCache;
use Kirby\Content\VersionId;

/**
 * Kirby's content lock is per model, so module edits wouldn't lock the
 * page they belong to. This class mirrors module changes as a changes
 * version with identical content on the host page: no form diff, but
 * the file carries the editor's lock, giving the whole page Kirby's
 * native lock UI and attribution. Publishing or discarding the host
 * deletes the mirror inside core (Changes::save() drops no-diff
 * versions); sync() covers the remaining cases.
 */
class HostLock
{
  // The page or site whose Panel view hosts the module's field
  public static function hostOf(Page $module): Page|Site|null
  {
    $container = $module->parent();
    if (!$container?->isModuleContainer()) {
      return null;
    }
    return $container->parentModel();
  }

  public static function ensureUnlocked(Page|Site $host): void
  {
    $lock = $host->lock();
    if ($lock?->isLocked()) {
      throw new LockedContentException($lock);
    }
    if ($host instanceof Page && $outerHost = static::hostOf($host)) {
      static::ensureUnlocked($outerHost);
    }
  }

  // Creates, refreshes or removes the mirror, depending on whether any
  // module below the host still has unsaved changes. A host can be a
  // module itself, so this continues up to the page.
  public static function sync(Page|Site $host): void
  {
    static::mirror($host, App::instance()->language()?->code() ?? 'default');
    if ($host instanceof Page && $outerHost = static::hostOf($host)) {
      static::sync($outerHost);
    }
  }

  private static function mirror(Page|Site $host, string $language): void
  {
    $changes = $host->version('changes');
    $latest = $host->version('latest');

    if (static::hasPendingModules($host, $language)) {
      // The save refreshes the lock's mtime and owner in every case
      $content = $changes->exists($language)
        ? $changes->content($language)
        : $latest->content($language);
      $changes->save($content->toArray(), $language);
      return;
    }

    if (!$changes->exists($language)) {
      return;
    }

    // The identity check spares real unsaved field changes. isIdentical
    // reads raw storage and can't succeed while the language has no
    // translation file yet. Compare the fallback content instead,
    // ignoring lock and uuid like core does.
    $strip = fn(array $fields) => array_diff_key($fields, ['lock' => null, 'uuid' => null]);
    $identical = $latest->exists($language)
      ? $changes->isIdentical($latest, $language)
      : $strip($changes->content($language)->toArray()) == $strip($latest->content($language)->toArray());

    if ($identical) {
      $changes->delete($language);
    }
  }

  // An unchanged mirror holds the default language's texts for everything
  // untranslated, so it has to follow the content it was copied from
  public static function refresh(Page|Site $host, Page|Site $old): void
  {
    if (ModulesField::names($host) === []) return;

    $changes = $host->version('changes');
    $latest = $host->version('latest');
    foreach (Languages::ensure() as $language) {
      if (!$changes->exists($language) || !$old->version('changes')->isIdentical('latest', $language)) {
        continue;
      }
      $mirror = $changes->read($language);
      $modified = $changes->modified($language);
      $fields = array_intersect_key(
        $latest->content($language)->toArray(),
        $mirror + ($latest->read($language) ?? [])
      );
      if ($changes->lock($language)->isActive()) $fields['lock'] = $mirror['lock'] ?? null;

      static::writeChanges($host, $language, $fields, $modified);
    }
  }

  // Written directly to keep the editor's lock and its age
  public static function writeChanges(Page|Site $model, Language $language, array $fields, ?int $modified): void
  {
    $storage = $model->storage();
    $storage->update(VersionId::changes(), $language, $fields);
    if ($storage instanceof PlainTextStorage) {
      touch($storage->contentFile(VersionId::changes(), $language), $modified);
    }
    VersionCache::remove($model->version('changes'), $language);
  }

  // Delete and move affect the changes of every language
  public static function syncAll(Page|Site $host): void
  {
    foreach (App::instance()->languages()->codes() as $code) {
      if ($host->version('changes')->exists($code) && static::hasPendingModules($host, $code)) {
        continue;
      }
      static::mirror($host, $code);
    }

    if ($host instanceof Page && $outerHost = static::hostOf($host)) {
      static::syncAll($outerHost);
    }
  }

  private static function pendingModules(Page|Site $host, string $language): \Generator
  {
    foreach ($host->children() as $container) {
      if (!$container->isModuleContainer()) {
        continue;
      }
      foreach ($container->children() as $module) {
        if ($module->version('changes')->exists($language)) {
          yield $module;
        }
      }
    }
  }

  public static function hasPendingModules(Page|Site $host, string $language): bool
  {
    foreach (static::pendingModules($host, $language) as $module) {
      return true;
    }
    return false;
  }

  // Resolves the page or site and the action from a path like
  // `api/pages/a+modules+b/changes/save`
  public static function changesRequest(string $path): ?array
  {
    $api = preg_quote(App::instance()->option('api.slug', 'api'), '!');
    $pattern = '!^' . $api . '/(site|pages/([^/]+))/changes/(save|discard|publish|unlock)$!';

    if (!preg_match($pattern, $path, $matches)) {
      return null;
    }

    $model = $matches[1] === 'site'
      ? App::instance()->site()
      : App::instance()->page(str_replace('+', '/', $matches[2]));

    return $model ? [$model, $matches[3]] : null;
  }

  // A module lock and its host mirror are separate models, so 5.5's per-view
  // auto-unlock releases only one; unlock() ignores locks the user doesn't own.
  public static function cascadeUnlock(Page|Site $model): void
  {
    $language = App::instance()->language()?->code() ?? 'default';

    $model->version('changes')->unlock($language);

    $host = $model;
    while ($host instanceof Page && $host = static::hostOf($host)) {
      $host->version('changes')->unlock($language);
    }

    static::unlockModules($model, $language);
  }

  private static function unlockModules(Page|Site $host, string $language): void
  {
    foreach (static::pendingModules($host, $language) as $module) {
      $module->version('changes')->unlock($language);
      static::unlockModules($module, $language);
    }
  }

}
