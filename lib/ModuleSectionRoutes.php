<?php

namespace Medienbaecker\Modules;

use Kirby\Blueprint\Blueprint;
use Kirby\Cms\Language;
use Kirby\Cms\ModelWithContent;
use Kirby\Cms\Page;
use Kirby\Cms\Site;
use Kirby\Content\LockedContentException;
use Kirby\Content\VersionCache;
use Kirby\Exception\FormValidationException;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Exception\NotFoundException;
use Kirby\Exception\PermissionException;
use Kirby\Filesystem\Dir;
use Kirby\Form\Form;
use Kirby\Toolkit\Str;

class ModuleSectionRoutes
{
  public static function resolveModule(string $childId): Page
  {
    $child = kirby()->page(str_replace('+', '/', $childId));
    if (!$child?->isAccessible()) {
      throw new NotFoundException('Module not found');
    }
    return $child;
  }

  public static function ensureModuleAndHostUnlocked(Page $child): void
  {
    $lock = $child->lock();
    if ($lock?->isLocked()) {
      throw new LockedContentException($lock);
    }
    if ($host = HostLock::hostOf($child)) {
      HostLock::ensureUnlocked($host);
    }
  }

  // Same 404 as resolveModule(): a permission error would leak whether the
  // ID exists in another container.
  public static function assertChildOf(Page $child, ?Page $container): void
  {
    if (!$container || !$child->parent()?->is($container)) {
      throw new NotFoundException('Module not found');
    }
  }

  public static function loadFields(?Page $container, string $childId): array
  {
    $child = self::resolveModule($childId);
    self::assertChildOf($child, $container);

    $form    = Form::for($child, 'current');
    $fields  = $form->fields();
    // Blueprint values only - stripping passthrough (`hidden`, `uuid`, `lock`)
    // keeps out-of-band content state from riding back through /changes/save.
    $values  = fn () => array_diff_key($fields->toFormValues(), $fields->passthrough());
    $latest  = $values();
    $changes = $child->version('changes');

    if ($changes->exists('current')) {
      $form->fill(input: $changes->content('current')->toArray());
    }

    return [
      'values' => $values(),
      'original' => $latest,
      // `label` can derive from fields; the client refreshes it from here after
      // a save, sparing a full field refetch.
      'moduleName' => ModuleSectionItem::label($child),
      // The columns of each tab with the resolved field props for k-model-form
      'columns' => $child->blueprint()->tabs()->toArray(
        fn ($tab) => $tab->columns($fields)
      ),
    ];
  }

  // Fields for many modules in one request: an extreme page would otherwise
  // boot Kirby once per module. A bad id fails only its own entry.
  public static function loadFieldsBatch(?Page $container, array $ids): array
  {
    $result = [];
    foreach ($ids as $childId) {
      try {
        $result[$childId] = self::loadFields($container, $childId);
      } catch (\Throwable) {
        $result[$childId] = self::retryLoadFields($container, $childId);
      }
    }
    return $result;
  }

  private static function retryLoadFields(?Page $container, string $childId): array
  {
    VersionCache::reset();

    try {
      return self::loadFields($container, $childId);
    } catch (\Throwable) {
      return ['error' => true];
    }
  }

  public static function duplicate(?Page $container, string $childId, ?string $slug = null): array
  {
    $child = self::resolveModule($childId);
    self::assertChildOf($child, $container);
    HostLock::ensureUnlocked($container->parentModel());

    // Kirby's default slug appends a locale suffix (-copy / -kopie / …) and
    // collides on the second duplicate.
    $slug ??= ModuleRegistry::duplicateSlug(
      $child->parent()->id(),
      $child->slug()
    );
    $duplicate = $child->duplicate($slug, ['children' => true, 'files' => true]);
    self::removeCopiedChanges($duplicate->root());

    // A hidden source always duplicates as hidden; autopublish only decides
    // what happens when the source was visible.
    $language = kirby()->defaultLanguage()?->code();
    $hidden = self::isHiddenEverywhere($child)
      || self::isInvalid($child)
      || !self::shouldAutopublish($child->blueprint(), $container);
    $duplicate = kirby()->impersonate(
      'kirby',
      fn() => self::writeHidden($duplicate, $hidden ? 'true' : $child->content($language)->hidden()->value(), $language)
    );

    // Carry pending changes via the Version API, not a raw directory copy:
    // raw files carry the source's `Uuid:` and `Lock:`. Skipped when another
    // user holds the lock.
    $copies = [];
    foreach ([$duplicate, ...$duplicate->index(true)] as $copy) {
      $copies[substr($copy->id(), strlen($duplicate->id()))] = $copy;
    }
    $pairs = [];
    $uuids = [];
    foreach ([$child, ...$child->index(true)] as $source) {
      if (!$copy = $copies[substr($source->id(), strlen($child->id()))] ?? null) continue;
      $pairs[] = [$source, $copy];
      $uuids[(string) $source->uuid()] = (string) $copy->uuid();
      foreach ($source->files() as $file) {
        $uuids[(string) $file->uuid()] = (string) $copy->file($file->filename())?->uuid();
      }
    }
    foreach ($pairs as [$source, $copy]) {
      self::carryChanges($source, $copy, $language, $uuids);
    }

    $duplicate = self::promote($duplicate, $child->num() + 1);

    // The copied changes version may add pending changes to the host.
    HostLock::sync($container->parentModel());

    return ['status' => 'ok', 'id' => $duplicate->id()];
  }

  private static function carryChanges(Page $source, Page $copy, ?string $language, array $uuids): void
  {
    if ($source->lock()?->isLocked()) {
      return;
    }

    $sourceChanges = $source->version('changes');
    $codes = kirby()->multilang()
      ? kirby()->languages()->codes()
      : ['default'];

    foreach ($codes as $code) {
      if (!$sourceChanges->exists($code)) continue;
      $fields = array_map(
        fn($value) => is_string($value) ? strtr($value, $uuids) : $value,
        $sourceChanges->read($code) ?? []
      );
      // Pin the copy's fresh uuid: publishing replaces latest wholesale.
      if ($uuid = $copy->content($code)->get('uuid')->value()) {
        $fields['uuid'] = $uuid;
      } else {
        unset($fields['uuid']);
      }
      if ($code === ($language ?? 'default')) {
        $fields['hidden'] = $copy->content($language)->hidden()->value();
      }
      $copy->version('changes')->create($fields, $code);
    }
  }

  // Kirby copies child folders as they are, `_changes` included
  private static function removeCopiedChanges(string $root): void
  {
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::SELF_FIRST
    );

    $dirs = [];
    foreach ($iterator as $item) {
      if ($item->isDir() && $item->getFilename() === '_changes') {
        $dirs[] = $item->getPathname();
      }
    }

    foreach ($dirs as $dir) {
      Dir::remove($dir);
    }
  }

  public static function sort(?Page $container, array $ids): void
  {
    if (!$container) return;
    HostLock::ensureUnlocked($container->parentModel());

    // Modules missing from the given order keep their place: the current
    // user might not see them.
    $current = $container->children()->keys();
    $sorted  = array_values(array_intersect($ids, $current));
    $order   = array_replace($current, array_combine(
      array_keys(array_intersect($current, $sorted)),
      $sorted
    ));

    kirby()->impersonate('kirby', function () use ($order) {
      foreach ($order as $index => $id) {
        kirby()->page($id)->changeStatus('listed', $index + 1);
      }
    });
  }

  public static function move(ModulesField $field, string $childId, array $ids): array
  {
    $child     = self::resolveModule($childId);
    $container = $field->container();

    if ($container && $child->parent()?->is($container)) {
      self::sort($container, $ids);
      return ['status' => 'ok'];
    }

    $host = $field->model();
    if (
      $child->isModule() === false ||
      $host->is($child) ||
      ($host instanceof Page && $host->isDescendantOf($child))
    ) {
      throw new NotFoundException('Module not found');
    }

    if ($host->guards()->isAvailable('update') === false) {
      throw new PermissionException();
    }

    self::assertMovable($child, $host);
    $field->ensureRoom();

    $container ??= $field->createContainer();
    $moved = self::moveTo($child, $container);

    self::sort($container, array_map(
      fn($id) => $id === $childId ? $moved->id() : $id,
      $ids
    ));

    return ['status' => 'ok'];
  }

  public static function canMove(Page $child): bool
  {
    if (isset($child->blueprint()->options()['move'])) {
      return $child->guards()->isAvailable('move');
    }

    return kirby()->user()?->role()->permissions()
      ->for('medienbaecker.modules', 'move') !== false;
  }

  public static function assertMovable(Page $child, Page|Site $targetHost): void
  {
    if (self::canMove($child) === false) {
      throw new PermissionException(
        key: 'page.move.permission',
        data: ['slug' => $child->slug()]
      );
    }

    self::ensureModuleAndHostUnlocked($child);
    HostLock::ensureUnlocked($targetHost);
  }

  private static function moveTo(Page $child, Page $container): Page
  {
    $source = $child->parent();

    $moved = kirby()->impersonate('kirby', function () use ($child, $container) {
      $slug = ModuleRegistry::moveSlug($child, $container);

      if ($slug !== $child->uid()) {
        // Without the default language this only sets a URL key, not the folder name.
        $child = $child->changeSlug($slug, kirby()->defaultLanguage()?->code());
      }

      return $child->move($container);
    });

    $container->purge();
    self::sort($container, [
      ...array_values(array_diff($container->children()->keys(), [$moved->id()])),
      $moved->id(),
    ]);

    $source->purge();
    self::sort($source, []);

    return $moved;
  }

  public static function deleteAll(ModulesField $field): void
  {
    // Snapshot ids so the delete loop doesn't iterate over a children
    // collection that the deletes themselves mutate.
    $ids = $field->children()->keys();
    foreach ($ids as $id) {
      $child = kirby()->page($id);
      if (!$child) continue;
      self::ensureModuleAndHostUnlocked($child);
      $child->guards()->ensureExecutable('delete', true);
    }
    foreach ($ids as $id) {
      $child = kirby()->page($id);
      $child?->delete(true);
    }
  }

  public static function toggleVisibility(?Page $container, string $childId, bool $hidden): array
  {
    $child = self::resolveModule($childId);
    self::assertChildOf($child, $container);
    if ($child->isHidden() !== $hidden) self::flipHidden($child);
    return ['status' => 'ok'];
  }

  public static function canToggleVisibility(Page $child): bool
  {
    if (self::visibilityLanguage($child) !== null) {
      return $child->guards()->isAvailable('update');
    }

    // The hidden state is written to the default language, which guards
    // can lock while the current one is editable
    $kirby = kirby();
    $current = $kirby->language()?->code();

    try {
      $kirby->setCurrentLanguage($kirby->defaultLanguage()?->code());
      return $child->guards()->isAvailable('update');
    } finally {
      $kirby->setCurrentLanguage($current);
    }
  }

  public static function flipHidden(Page $child): bool
  {
    self::ensureModuleAndHostUnlocked($child);
    $hidden = $child->isHidden();
    $language = self::visibilityLanguage($child);

    if ($hidden) {
      self::ensureNoPendingChanges($child, $language);
      self::ensureValid($child, $language);
    }

    if ($language === null) {
      self::writeHidden($child, $hidden ? null : 'true', kirby()->defaultLanguage()?->code());
      return !$hidden;
    }

    $child->guards()->ensureAvailable('update');
    $hiddenLanguages = self::hiddenLanguages($child);
    $hiddenLanguages = $hidden
      ? array_diff($hiddenLanguages, [$language])
      : [...$hiddenLanguages, $language];
    $value = count($hiddenLanguages) === kirby()->languages()->count()
      ? 'true'
      : implode(', ', $hiddenLanguages);

    // One value on the default language, which guards can lock
    // while the current one is editable
    kirby()->impersonate('kirby', fn() => self::writeHidden(
      $child,
      $value ?: null,
      kirby()->defaultLanguage()->code()
    ));
    return !$hidden;
  }

  // Without a language, the module is about to show in all of them
  private static function ensureNoPendingChanges(Page $child, ?string $language): void
  {
    if (
      $child->hasPendingChangesDeep()
      || ($language !== null && ModuleChangesCascade::hasPending($child, self::sourceLanguage($child, $language)))
    ) {
      throw new InvalidArgumentException(message: t('modules.visibility.unsaved'));
    }
    if ($language !== null) return;

    $pending = array_filter(
      self::translations($child),
      fn($code) => ModuleChangesCascade::hasPending($child, $code)
    );
    if ($pending !== []) {
      throw new InvalidArgumentException(message: tt('modules.visibility.unsaved.languages', [
        'languages' => self::languageNames($pending)
      ]));
    }
  }

  public static function hasVisibilityPerLanguage(Page $module): bool
  {
    return kirby()->multilang() && (
      ModulesField::forModule($module)?->visibilityPerLanguage()
      ?? option('medienbaecker.modules.visibilityPerLanguage', false) === true
    );
  }

  // The language the visibility button works for, null for all of them.
  // The default language always stands for the whole module.
  private static function visibilityLanguage(Page $child): ?string
  {
    if (self::hasVisibilityPerLanguage($child) === false || kirby()->language()->isDefault()) {
      return null;
    }
    return kirby()->language()->code();
  }

  public static function isHiddenEverywhere(Page $child): bool
  {
    return $child->content(kirby()->defaultLanguage()?->code())->hidden()->toBool();
  }

  private static function hiddenLanguages(Page $child): array
  {
    return array_filter(
      kirby()->languages()->codes(),
      fn($code) => $child->isHidden($code)
    );
  }

  private static function ensureValid(Page $child, ?string $language): void
  {
    $errors = self::formErrors($child, $language);
    if ($errors === []) return;

    $details = [];
    foreach ($errors as $code => $fields) {
      foreach ($fields as $name => $error) {
        $prefix = count($errors) > 1 ? self::languageNames([$code]) . ': ' : '';
        $details["$code/$name"] = [...$error, 'label' => $prefix . $error['label']];
      }
    }

    throw new FormValidationException(
      message: kirby()->multilang()
        ? tt('modules.visibility.invalid', ['languages' => self::languageNames(array_keys($errors))])
        : t('error.form.incomplete'),
      details: $details
    );
  }

  // Mirror to _changes too. Version::publish overwrites latest with the
  // changes content, so a pending publish would otherwise undo the toggle.
  private static function writeHidden(Page $child, ?string $value, ?string $language): Page
  {
    $language ??= 'default';
    $writer = $child instanceof ModulePage ? $child->allowHiddenWrite() : $child;
    // Re-assign $child: update() moves the previous instance to immutable storage.
    $child = $writer->update(['hidden' => $value], $language);

    $changes = $child->version('changes');
    if ($changes->exists($language)) {
      HostLock::writeChanges(
        $child,
        Language::ensure($language),
        [...$changes->read($language), 'hidden' => $value],
        $changes->modified($language)
      );
    }

    return $child;
  }

  public static function createContainer(ModelWithContent $model, string $slug, ?string $headline = null): Page
  {
    if ($container = ModulesField::findContainer($model, $slug)) {
      return $container;
    }

    $headline ??= Str::ucfirst(str_replace(['-', '_'], ' ', $slug));

    return kirby()->impersonate('kirby', fn() => $model->createChild([
      'content'  => ['title' => $headline],
      'slug'     => $slug,
      'template' => 'modules',
    ])->publish());
  }

  public static function shouldAutopublish(?Blueprint $blueprint, Page $container): bool
  {
    return self::asBool($blueprint?->autopublish())
      ?? ModulesField::forContainer($container)?->autopublish()
      ?? option('medienbaecker.modules.autopublish', false) === true;
  }

  private static function asBool(mixed $value): ?bool
  {
    return is_bool($value) ? $value : null;
  }

  public static function applyAutopublish(Page $module): Page
  {
    if (
      self::shouldAutopublish($module->blueprint(), $module->parent())
      && !self::isInvalid($module)
    ) {
      return $module;
    }

    return kirby()->impersonate(
      'kirby',
      fn() => self::writeHidden($module, 'true', kirby()->defaultLanguage()?->code())
    );
  }

  public static function reconcileVisibility(Page $module): Page
  {
    if (self::isHiddenEverywhere($module) || !self::isInvalid($module)) {
      return $module;
    }
    return kirby()->impersonate(
      'kirby',
      fn() => self::writeHidden($module, 'true', kirby()->defaultLanguage()?->code())
    );
  }

  public static function promote(Page $module, ?int $position = null): Page
  {
    return kirby()->impersonate(
      'kirby',
      fn() => $module->publish()->changeStatus('listed', $position)
    );
  }

  public static function isInvalid(Page $module): bool
  {
    if (kirby()->multilang() === false) return self::formErrors($module) !== [];

    $visible = array_filter(kirby()->languages()->codes(), fn($code) => !$module->isHidden($code));
    $sources = array_unique(array_map(fn($code) => self::sourceLanguage($module, $code), $visible));

    foreach ($sources as $code) {
      if (self::formErrors($module, $code) !== []) return true;
    }
    return false;
  }

  // Without a saved translation, a language shows the default one's content
  private static function sourceLanguage(Page $module, string $language): string
  {
    return $module->version('latest')->exists($language)
      ? $language
      : kirby()->defaultLanguage()->code();
  }

  // Languages without a saved translation repeat the default language
  private static function translations(Page $module): array
  {
    return array_filter(
      kirby()->languages()->codes(),
      fn($code) => $module->version('latest')->exists($code)
    );
  }

  private static function languageNames(array $codes): string
  {
    return implode(', ', array_map(fn($code) => kirby()->language($code)->name(), $codes));
  }

  private static function formErrors(Page $module, ?string $language = null): array
  {
    $codes = match (true) {
      $language !== null   => [$language],
      kirby()->multilang() => self::translations($module),
      default              => ['current'],
    };
    $fields = $module->blueprint()->fields();
    $errors = [];
    foreach ($codes as $code) {
      $form = new Form(fields: $fields, model: $module, language: $code);
      $form->fill($module->content($code)->toArray());
      if ($invalid = $form->errors()) $errors[$code] = $invalid;
    }
    return $errors;
  }
}
