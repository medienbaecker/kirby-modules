<?php

namespace Medienbaecker\Modules;

use Kirby\Cms\Page;
use Kirby\Cms\Pages;
use Kirby\Cms\Site;
use Kirby\Content\Field;
use Kirby\Content\VersionId;
use Kirby\Http\Uri;
use Kirby\Toolkit\Html;
use Kirby\Toolkit\Str;
use Throwable;

class ModulePage extends Page
{
  public function changeTemplate(string $template): static
  {
    return ModuleSectionRoutes::reconcileVisibility(parent::changeTemplate($template));
  }

  private static array $ownerBlueprints = [];
  private static array $resolving = [];

  // Kirby derives the change-template list, its permission and its validation
  // from this one method, so scoping it to the owning field is what keeps a
  // module from being changed to a type that field does not allow. Building
  // that field asks its own items for permissions, which lands back here.
  //
  // That shortcut only applies to the unscoped call (changeTemplate). A call
  // that names a field (e.g. the page-create dialog asking for a "+" button
  // inside one of the module's own pages fields) must resolve against this
  // page's own blueprint instead, or it wrongly offers the module-type list.
  public function blueprints(string|null $inField = null): array
  {
    $container = $this->parent();
    $key = $container?->parentModel()?->id() . '/' . $container?->slug();

    if ($inField !== null || $container === null || isset(self::$resolving[$key])) {
      return parent::blueprints($inField);
    }

    if (array_key_exists($key, self::$ownerBlueprints) === false) {
      self::$resolving[$key] = true;

      try {
        self::$ownerBlueprints[$key] = $this->ownerField()?->blueprints();
      } finally {
        unset(self::$resolving[$key]);
      }
    }

    return self::$ownerBlueprints[$key] ?? parent::blueprints($inField);
  }

  // Build only the field that owns the container. Building all of the host's
  // fields also instantiates the others (e.g. files) and can error outside a
  // normal request.
  public function ownerField(): ?ModulesField
  {
    return ModulesField::forModule($this);
  }

  private bool $hiddenWriteAllowed = false;

  public function allowHiddenWrite(): static
  {
    $this->hiddenWriteAllowed = true;
    return $this;
  }

  public function update(
    array|null $input = null,
    string|null $languageCode = null,
    bool $validate = false
  ): static {
    $allowed = $this->hiddenWriteAllowed;
    $this->hiddenWriteAllowed = false;
    if (!$allowed && is_array($input)) {
      // match Kirby's key normalization: " hidden", "hidden!" etc. all store as hidden
      $input = array_filter($input, fn($k) => Str::slug((string) $k) !== 'hidden', ARRAY_FILTER_USE_KEY);
    }
    return parent::update($input, $languageCode, $validate && !$this->isHidden());
  }

  public function previewUrl(VersionId|string $versionId = 'latest'): string|null
  {
    if (!$this->isHidden()) {
      return parent::previewUrl($versionId);
    }

    if ($this->guards()->isAvailable('preview') === false) {
      return null;
    }

    $isChanges = $versionId instanceof VersionId
      ? $versionId->is('changes')
      : $versionId === 'changes';

    $query = [
      '_token'  => $this->version($versionId)->previewToken(),
      '_module' => $this->slug(),
    ];
    if ($isChanges) {
      $query['_version'] = 'changes';
    }

    return (new Uri($this->hostPage()->url(), [
      'query'    => $query,
      'fragment' => $this->slug(),
    ]))->toString();
  }

  public function render(
    array $data = [],
    $contentType = 'html',
    VersionId|string|null $versionId = null
  ): never {
    $parentUrl = $this->hostPage()->url();
    $query = [];

    $hidden = $this->isHidden();
    $token = (string) get('_token');
    $version = (string) get('_version');

    if ($hidden) {
      $query['_module'] = $this->slug();
      if ($token !== '') $query['_token'] = $token;
    }

    if ($version === 'changes' && $token !== '') {
      $query['_module'] = $this->slug();
      $query['_token']  = $token;
      $query['_version'] = $version;
    }

    if (!empty($query)) {
      $parentUrl .= '?' . http_build_query($query);
    }

    go($parentUrl . '#' . $this->slug());
  }

  public function toHtml(array $params = []): string
  {
    $name = str_replace('module.', '', $this->intendedTemplate()->name());
    $render = fn(): string => snippet('modules/' . $name, [
      'page' => $this->parents()->first() ?? $this->site(),
      'module' => $this,
      ...$params
    ], true);

    // Force the changes version during a verified preview so authors see
    // pending edits before publish.
    if ($this->isChangesPreviewRequest()) {
      return VersionId::render(VersionId::changes(), $render);
    }

    return $render();
  }

  private function isChangesPreviewRequest(): bool
  {
    if (get('_module') !== $this->slug()) return false;
    if (get('_version') !== 'changes') return false;
    $token = (string) get('_token');
    if ($token === '') return false;
    $expected = $this->version('changes')->previewToken();
    return hash_equals($expected, $token);
  }

  public function renderModule(array $params = []): void
  {
    echo $this->toHtml($params);
  }

  public function page(): Page|Site
  {
    return $this->parent()->parentModel();
  }

  public function hostPage(): Page|Site
  {
    $page = $this->page();
    return $page instanceof self && !$page->isHidden() ? $page->hostPage() : $page;
  }

  public function hasTemplate(): bool
  {
    return ModuleRegistry::hasBlueprint($this->intendedTemplate()->name());
  }

  private bool $resolvingLabel = false;

  public function title(): Field
  {
    $label = $this->labelText();

    return new Field($this, 'title', $label !== '' ? $label : $this->moduleName());
  }

  // `<small>` is a note for the card, unless there is nothing else
  public function labelText(): string
  {
    $label = $this->labelHtml() ?? '';
    $text = trim(Html::decode(preg_replace('!<small\b.*?</small>!is', '', $label)));

    return $text !== '' ? $text : Html::decode($label);
  }

  public function labelHtml(): ?string
  {
    // The flag stops a `label` of {{ module.title }} recursing back into title().
    if ($this->resolvingLabel === false && $this->hasTemplate()) {
      $label = $this->blueprint()->label();
      if (is_string($label)) {
        $this->resolvingLabel = true;
        try {
          $resolved = $this->toSafeString($label, ['module' => $this]);
        } finally {
          $this->resolvingLabel = false;
        }
        if ($resolved !== '') {
          return $resolved;
        }
      }
    }

    return null;
  }

  public function moduleName(): string
  {
    if (!$this->hasTemplate()) {
      return t('modules.missingTemplate');
    }
    return (string) $this->blueprint()->title();
  }

  public function moduleId(): string
  {
    return str_replace('.', '--', $this->intendedTemplate()->name());
  }

  public function parents(): Pages
  {
    $parents = parent::parents();
    return $parents->filter('intendedTemplate', '!=', 'modules');
  }

  public function isMovableTo(Page|Site $parent): bool
  {
    if (!$parent instanceof Page || !$parent->isModuleContainer()) {
      return false;
    }

    // A taken slug is no blocker: the move renames the module first.
    try {
      $this->clone(['slug' => ModuleRegistry::moveSlug($this, $parent)])->guards()->ensureExecutable('move', $parent);
      return true;
    } catch (Throwable) {
      return false;
    }
  }

  public function metaDefaults(): array
  {
    return ['robotsIndex' => false];
  }
}
