<template>
  <k-field :id="id" :class="['k-modules-field', $attrs.class]" :help="help" :input="false" :label="label"
    :disabled="disabled" :name="name" :required="Boolean(min)" :style="$attrs.style" :type="type">
    <template v-if="buttons.length" #options>
      <k-button-group :buttons="buttons" size="xs" variant="filled" />
    </template>
    <k-dropdown ref="options" :options="dropdownOptions" align-x="end" />
    <k-validator v-if="!isLoading" class="k-modules-validator" :count="modules.length" :max="max" :min="min">
      <k-draggable :list="modules" :options="dragOptions" :group="'k-modules:' + parent" :data="{ accepts }"
        :move="onMove" @change="onDragChange" @start="onDragStart" @end="onDragEnd" class="k-modules-list"
        :data-layout="layout">
        <k-module-card v-for="module in modules" :key="module.id + ':' + module.template" :module="module"
          :expanded="expanded[module.id] === true" :loading="!!loadingModules[module.id]"
          :selected="selectedModule === module.id" :values="currentValues(module.id)"
          :columns="fieldData[module.id]?.columns" :page-url="$api.pages.url(module.id)"
          :has-error="!!(fieldData[module.id] && fieldData[module.id].error)" :can-add="canAdd" :is-full="isFull" @toggle="toggle(module)"
          @toggle-visibility="toggleVisibility(module)" @select="select(module)" @input="onInput(module, $event)"
          @add="addAt(module, $event)" @edit="edit(module)" @remove="remove(module)" @duplicate="duplicate(module)"
          @move="moveModule(module)" @change-type="changeType(module)" @change-slug="changeSlug(module)"
          @sort="sortModule(module, $event)" />
      </k-draggable>
    </k-validator>
    <k-empty v-if="isLoading" class="k-modules-empty" icon="loader">
      {{ $t("loading") }}
    </k-empty>
    <k-empty v-else class="k-modules-empty" icon="box" v-on="canAdd ? { click: () => add() } : {}">
      {{ empty }}
    </k-empty>
    <footer v-if="!isLoading && modules.length && canAdd" class="k-modules-footer">
      <k-button icon="add" size="xs" variant="filled" :title="$t('add')" @click="add()" />
    </footer>
  </k-field>
</template>

<script>
import ModuleCard from "./ModuleCard.vue";

// Not every action that changes the list reloads the view, so the list
// refreshes itself after those that don't, like core's pages field.
const REFRESH_EVENTS = [
  "model.update",
  "page.changeSlug",
  "page.changeStatus",
  "page.changeTemplate",
  "page.changeTitle",
  "page.create",
  "page.delete",
  "page.duplicate",
];

const SAVE_INTERVAL = 500;

const fields = new Set();
const moduleRequests = new Set();
const pageRequests = new Set();
let pageRequestsStarted = 0;

// The dirty marker (see dirtyParent) must never reach the server:
// unknown fields in a save/publish payload pass through into the
// content file.
function wrapContentRequest(panel) {
  const content = panel.content;
  if (content.request._wrapped) return;
  const original = content.request.bind(content);
  content.request = (method = "save", values = {}, env = {}) => {
    const clean = Object.fromEntries(
      Object.entries(values).filter(([key]) => !key.startsWith("_modulesChanged_")),
    );
    if (method === "save") return original(method, clean, env);

    if (method === "publish") {
      for (const field of fields) field.saveMerged();
    }
    for (const field of fields) field.flushChanges();
    const saved = method === "publish" ? Promise.all(moduleRequests) : Promise.allSettled(moduleRequests);
    const request = Promise.all([saved, Promise.allSettled(pageRequests)])
      .then(() => original(method, clean, env))
      .then((response) => {
        if (method === "publish") {
          for (const field of fields) field.updateOriginals();
        }
        return response;
      })
      .finally(() => pageRequests.delete(request));
    pageRequests.add(request);
    pageRequestsStarted++;
    return request;
  };
  content.request._wrapped = true;

  // Kirby stays on the current language when this returns false
  const unlock = content.unlock.bind(content);
  content.unlock = async (env) => {
    if (content.isCurrent(env)) {
      for (const field of fields) {
        field.saveMerged();
        field.flushChanges();
      }
      await Promise.allSettled(moduleRequests);
      if ([...fields].some((field) => field.hasFailedSaves())) return false;
    }
    return unlock(env);
  };
}

export default {
  components: {
    "k-module-card": ModuleCard,
  },

  inheritAttrs: false,

  props: {
    disabled: Boolean,
    empty: String,
    // Field and model API endpoints, passed by k-model-form
    endpoints: Object,
    help: String,
    id: String,
    label: String,
    layout: String,
    max: Number,
    min: Number,
    name: String,
    templates: {
      type: Array,
      default: () => [],
    },
    type: String,
  },

  // The field holds no value and never emits these events. They must still
  // be declared: Kirby binds undeclared listeners of components without
  // inherited attrs to the root element, so native `input` and `submit`
  // events from the module forms would bubble into the host form.
  emits: ["blur", "focus", "input", "submit"],

  data() {
    return {
      modules: [],

      expanded: {},
      fieldData: {},
      changes: {},
      drafts: {},
      serverPendingIds: [],
      descendantPendingIds: [],
      loadingModules: {},

      isLoading: true,
      selectedModule: null,
      pendingInsert: null,
      dragScrollShift: 0,
    };
  },

  computed: {
    dragOptions() {
      return {
        handle: ".k-sort-handle",
        draggable: ".k-module",
        // Grabbing shrinks the page; at the bottom the browser scrolls up. Undo that.
        fallbackOffset: { x: 0, y: this.dragScrollShift },
        onChoose: () => (this._scrollAtGrab = window.scrollY),
        emptyInsertThreshold: 40,
      };
    },
    storageKey() {
      return "kirby-modules:" + this.parent + ":" + this.name;
    },
    canAdd() {
      return !this.isFull && !this.isLocked && this.$panel.permissions.pages.create;
    },
    isFull() {
      return Boolean(this.max) && this.modules.length >= this.max;
    },
    fieldUrl() {
      return this.endpoints.field;
    },
    // API path of the page or site that holds the field
    parent() {
      return this.endpoints.model.replace(/^\//, "");
    },
    // Nested fields report to their outer field through modules.dirty
    isViewField() {
      return this.parent === this.$panel.view.props.api?.replace(/^\//, "");
    },
    // The view's model (the host page) is locked by another user
    isHostLocked() {
      return this.$panel.view.props.lock?.isLocked === true;
    },
    isLocked() {
      return this.disabled || this.isHostLocked;
    },
    buttons() {
      if (this.isLocked || this.isLoading) return [];
      const buttons = [
        { icon: "cog", title: this.$t("options"), click: () => this.$refs.options?.toggle() },
      ];
      if (this.canAdd) {
        buttons.push({ icon: "add", text: this.$t("add"), click: () => this.add(), responsive: true });
      }
      return buttons;
    },
    dropdownOptions() {
      return [
        {
          text: this.$t("modules.expandAll"),
          icon: "expand",
          click: () => this.expandAll(),
          disabled: this.isFullyExpanded,
        },
        {
          text: this.$t("modules.collapseAll"),
          icon: "collapse",
          click: () => this.collapseAll(),
          disabled: this.isFullyCollapsed,
        },
        "-",
        {
          text: this.$t("delete.all"),
          icon: "trash",
          click: () => this.$panel.dialog.open({
            component: "k-remove-dialog",
            props: { text: this.$t("modules.deleteAll.confirm") },
            on: {
              submit: async () => {
                await this.queuePageRequest(() => this.$api.post(this.fieldUrl + "/deleteAll"));
                this.$panel.dialog.close();
                this.fetch();
              },
            },
          }),
          disabled: !this.modules.length || this.modules.some((module) => !module.permissions.delete),
        },
      ];
    },
    isFullyExpanded() {
      return this.modules.length > 0 && this.modules.every((m) => this.expanded[m.id]);
    },
    isFullyCollapsed() {
      return this.modules.length > 0 && this.modules.every((m) => !this.expanded[m.id]);
    },
  },

  watch: {
    "$panel.language.code"(language, previous) {
      this.saveMerged(previous);
      this.flushChanges();
      this.fieldData = {};
      this.changes = {};
      this.drafts = {};
      this._merged = {};
      this._failedSaves = {};
      this.descendantPendingIds = [];
      this._lastReportedDirty = undefined;
      this._onReload();
    },
    // Saving the page only refreshes the props, without a new timestamp
    "$panel.view.props"() {
      this.syncDirtyState();
    },
    "$panel.view.timestamp"() {
      this._onReload();
    },
  },
  created() {
    wrapContentRequest(this.$panel);
    fields.add(this);
    this._merged = {};
    this._failedSaves = {};

    this.fetch();

    this._onRefresh = this.$helper.debounce(async (response) => {
      // A reloading view refreshes the list through its new timestamp.
      if (response?.redirect || response?.reload) return;
      await Promise.allSettled(pageRequests);
      this.fetch();
    }, 0);

    // A view reload can follow writes the field didn't make, like a plugin
    // saving module pages, so the values of modules without unsaved changes
    // load again. A language switch reloads the view as well, so both
    // watchers share one debounced reload.
    this._onReload = this.$helper.debounce(async () => {
      await Promise.allSettled(pageRequests);
      for (const [id, data] of Object.entries(this.fieldData)) {
        if (!this.changes[id] && !this.drafts[id] && !this._merged[id]) {
          data.stale = true;
        }
      }
      this.fetch();
    }, 0);

    for (const event of REFRESH_EVENTS) {
      this.$events.on(event, this._onRefresh);
    }

    this._onPublish = () => this.settleChanges("publish");
    this._onPublished = ({ parent }) => {
      if (parent?.replace(/^\//, "") === this.$panel.view.props.api?.replace(/^\//, "")) {
        this.settleChanges("publish");
      }
    };
    this._onDiscard = () => this.settleChanges("discard");
    this._onMoved = (event) => {
      if (!event?.parent || event.parent === this.parent) this.fetch();
    };
    this._onBeforeUnload = (event) => {
      this.flushChanges();
      if (moduleRequests.size || this.hasFailedSaves()) event.preventDefault();
    };
    this._onDescendantDirty = ({ parent, dirty }) => this.handleDescendantDirty(parent, dirty);
    // A stale module loads its values first, so the event's values don't
    // land on the ones from before the view reload.
    const loadedModule = async (api) => {
      const module = this.moduleByApi(api);
      if (!this.fieldData[module?.id]?.columns) return;
      if (this.fieldData[module.id].stale) await this.loadFieldsBatch([module]);
      return this.fieldData[module.id]?.columns ? module : undefined;
    };
    this._onRemoteUpdate = async ({ api, values }) => {
      const module = await loadedModule(api);
      if (module) this.onInput(module, { ...this.currentValues(module.id), ...values }, true);
    };
    this._onRemoteMerge = async ({ api, values }) => {
      const module = await loadedModule(api);
      if (module) this.mergeValues(module, { ...this.currentValues(module.id), ...values });
    };
    this.$events.on("modules.update", this._onRemoteUpdate);
    this.$events.on("modules.merge", this._onRemoteMerge);
    this.$events.on("modules.moved", this._onMoved);
    this.$events.on("content.publish", this._onPublish);
    this.$events.on("modules.published", this._onPublished);
    this.$events.on("content.discard", this._onDiscard);
    this.$events.on("modules.dirty", this._onDescendantDirty);
    this.$events.on("beforeunload", this._onBeforeUnload);
  },
  mounted() {
    document.addEventListener("mousedown", this.onClickOutside);
    document.addEventListener("focusin", this.onClickOutside, true);
  },
  unmounted() {
    this.saveMerged();
    this.flushChanges();
    fields.delete(this);
    for (const event of REFRESH_EVENTS) {
      this.$events.off(event, this._onRefresh);
    }
    this.$events.off("modules.update", this._onRemoteUpdate);
    this.$events.off("modules.merge", this._onRemoteMerge);
    this.$events.off("modules.moved", this._onMoved);
    this.$events.off("content.publish", this._onPublish);
    this.$events.off("modules.published", this._onPublished);
    this.$events.off("content.discard", this._onDiscard);
    this.$events.off("modules.dirty", this._onDescendantDirty);
    this.$events.off("beforeunload", this._onBeforeUnload);
    document.removeEventListener("mousedown", this.onClickOutside);
    document.removeEventListener("focusin", this.onClickOutside, true);
  },

  methods: {

    async fetch() {
      const language = this.$panel.language.code;
      try {
        const previousTemplates = new Map(this.modules.map((m) => [m.id, m.template]));

        const started = pageRequestsStarted;
        const response = await this.$api.get(this.fieldUrl);
        if (this.$panel.language.code !== language) return;
        if (pageRequestsStarted !== started) {
          this._onRefresh();
          return;
        }
        this.modules = response.modules;

        for (const module of this.modules) {
          const prev = previousTemplates.get(module.id);
          if (prev && prev !== module.template) {
            delete this.fieldData[module.id];
            delete this.changes[module.id];
          }
        }

        const collapsed = this.loadCollapsedState();
        const toLoad = this.modules.filter((m) => this.restoreExpandState(m, collapsed));

        this.reconcileState();
        await this.positionNewModule();

        this.loadFieldsBatch(toLoad, true);
      } catch (e) {
        if (e?.response?.status === 404) return;
        this.handleError(e);
      } finally {
        if (this.$panel.language.code === language) this.isLoading = false;
      }
    },

    // Returns true when fields still need loading (deferred to a batched
    // request); otherwise sets the expand state directly.
    restoreExpandState(module, collapsed) {
      if (collapsed.includes(module.id)) {
        this.expanded[module.id] = false;
        return false;
      }

      // Fields must load before k-model-form can render them, so defer the expand.
      const unknownChanges = module.hasPendingChanges && !this.changes[module.id];
      if (module.hasFields && (this.needsFieldData(module.id) || unknownChanges)) {
        return true;
      }
      this.expanded[module.id] = true;
      return false;
    },

    reconcileState() {
      const currentIds = new Set(this.modules.map((m) => m.id));
      const trackingMaps = [this.changes, this.fieldData, this.expanded, this.loadingModules, this._merged, this._failedSaves];

      for (const map of trackingMaps) {
        for (const id of Object.keys(map)) {
          if (!currentIds.has(id)) delete map[id];
        }
      }
      this.descendantPendingIds = this.descendantPendingIds.filter((id) => currentIds.has(id));
      this.saveCollapsedState();

      // Don't adopt another user's changes while they hold the page lock
      if (this.isHostLocked) {
        this.serverPendingIds = [];
        this.descendantPendingIds = [];
        this.undirtyParent();
        return;
      }

      // Server-side _changes not tracked locally (e.g. from a previous session)
      this.serverPendingIds = this.modules
        .filter((m) => m.hasPendingChanges && !this.changes[m.id] && !m.isLocked)
        .map((m) => m.id);

      this.syncDirtyState();
    },

    async positionNewModule() {
      if (!this.pendingInsert) return;
      const { id, known, position, focusInput } = this.pendingInsert;
      const newModule = this.modules.find((m) => (id ? m.id === id : !known.has(m.id)));
      if (!newModule) return;
      this.pendingInsert = null;

      if (position >= 0 && position !== this.modules.indexOf(newModule)) {
        const others = this.modules.filter((m) => m !== newModule);
        others.splice(position, 0, newModule);
        this.modules = others;
        await this.onSort();
      }
      this.$nextTick(() => {
        const el = this.$el.querySelector(`[data-module-id="${newModule.id}"]`);
        if (!el) return;
        el.focus();
        if (focusInput) this.focusFirstInput(el);
      });
    },

    // Mirror Kirby's internal drawer/dialog focus priority: explicit
    // [autofocus] first, then first form control. Polls because the
    // module's fields load asynchronously.
    focusFirstInput(el) {
      const selectors = [
        ".k-module-content :where([autofocus], [data-autofocus])",
        ".k-module-content :where(input:not([type=hidden]), textarea, select, [contenteditable=true], .input-focus):not([tabindex='-1'])",
      ];
      const deadline = Date.now() + 1000;
      const tryFocus = () => {
        for (const selector of selectors) {
          const input = el.querySelector(selector);
          if (input) { input.focus(); return; }
        }
        if (Date.now() < deadline) setTimeout(tryFocus, 50);
      };
      tryFocus();
    },

    // Batched so loading values isn't one request per module.
    async loadFieldsBatch(modules, reveal = false) {
      for (const m of modules) this.loadingModules[m.id] = true;
      const CHUNK = 30;
      const tasks = [];
      for (let i = 0; i < modules.length; i += CHUNK) {
        const chunk = modules.slice(i, i + CHUNK);
        tasks.push(
          this.loadFieldsChunk(chunk, reveal).then(() => {
            const collapsed = this.loadCollapsedState();
            for (const m of chunk) {
              delete this.loadingModules[m.id];
              if (reveal) this.expanded[m.id] = !collapsed.includes(m.id);
            }
          }),
        );
      }
      await Promise.all(tasks);
    },

    // After a language switch, the list loads the cards it reveals again.
    async loadFieldsChunk(modules, reveal) {
      const language = this.$panel.language.code;
      const started = pageRequestsStarted;
      try {
        const response = await this.$api.post(this.fieldUrl + "/fields", {
          ids: modules.map((m) => m.id),
        });
        if (this.$panel.language.code !== language) {
          if (!reveal) await this.loadFieldsChunk(modules);
          return;
        }
        if (pageRequestsStarted !== started) {
          await Promise.allSettled(pageRequests);
          return this.loadFieldsChunk(modules, reveal);
        }
        for (const module of modules) {
          const entry = response[module.id];
          if (!entry || entry.error) {
            this.fieldData[module.id] = { error: true };
            continue;
          }
          this.fieldData[module.id] = {
            columns: entry.columns,
            values: entry.values,
            original: JSON.stringify(entry.original),
          };
          module.moduleName = entry.moduleName;
        }
        const isOutdated = modules.some(({ id, hasPendingChanges }) => {
          const { values, original } = this.fieldData[id];
          return !hasPendingChanges && !this.changes[id] && values && JSON.stringify(values) !== original;
        });
        if (isOutdated) this._onRefresh();
      } catch (e) {
        if (this.$panel.language.code !== language) return;
        this.handleError(e);
        for (const module of modules) {
          this.fieldData[module.id] = { error: true };
        }
      }
      for (const module of modules) {
        const columns = this.fieldData[module.id]?.columns;
        if (!columns) continue;
        this.$events.emit("modules.load", {
          ...this.eventPayload(module),
          values: this.currentValues(module.id),
          columns: Object.values(columns).flatMap((tab) => Object.values(tab)),
        });
      }
    },

    async add(position = -1) {
      if (!this.canAdd) return;
      const known = new Set(this.modules.map((m) => m.id));
      await this.openModuleDialog(this.fieldUrl + "/create", ({ id }) => {
        this.pendingInsert = { id, position, focusInput: true };
      });
      // A type without anything to ask for is created without a dialog
      if (!this.$panel.dialog.isOpen) {
        this.pendingInsert = { known, position, focusInput: true };
        await this.fetch();
        this.pendingInsert = null;
      }
    },
    addAt(module, offset) {
      const index = this.modules.findIndex((m) => m.id === module.id);
      this.add(index + offset);
    },
    async duplicate(module) {
      try {
        for (const field of fields) {
          const ids = Object.keys(field._merged).filter((id) => (id + "/").startsWith(module.id + "/"));
          field.saveMerged(undefined, ids);
        }
        const { id } = await this.queuePageRequest(() =>
          this.$api.post(this.fieldUrl + "/duplicate/" + this.$api.pages.id(module.id)),
        );
        this.pendingInsert = { id };
        this.fetch();
      } catch (e) {
        this.handleError(e);
        await this.fetch();
      }
    },
    async settleSaves() {
      for (const field of fields) {
        field.saveMerged(undefined, Object.keys(field._failedSaves));
        field.flushChanges();
      }
      await Promise.allSettled([...moduleRequests, ...pageRequests]);
    },
    // These requests rename or rewrite module folders: running saves finish
    // first, and later saves and list refreshes wait for them.
    queuePageRequest(send) {
      const request = this.settleSaves()
        .then(send)
        .finally(() => pageRequests.delete(request));
      pageRequests.add(request);
      pageRequestsStarted++;
      return request;
    },
    async edit(module) {
      await this.settleSaves();
      this.$go(module.link);
    },
    async openModuleDialog(path, onSuccess) {
      await this.settleSaves();
      await this.$dialog(path, {
        on: {
          success: async (response) => {
            this.$panel.dialog.close();
            onSuccess?.(response);
            await this.fetch();
            await this.$nextTick();
            for (const event of [].concat(response.event ?? [])) {
              this.$events.emit(event, response);
            }
          },
        },
      });
    },
    changeType(module) {
      this.openModuleDialog("modules/change-type/" + this.$api.pages.id(module.id), () => {
        this.pendingInsert = { id: module.id };
      });
    },
    moveModule(module) {
      this.$dialog("modules/move/" + this.$api.pages.id(module.id), {
        on: { submit: ({ items }) => this.moveTo(module, items[0]) },
      });
    },
    moveTo(module, target) {
      if (!target) return;
      if (target.fields.length === 0) return this.$panel.dialog.close();
      if (target.fields.length === 1) return this.moveInto(module, target.api, target.fields[0].name);

      this.$panel.dialog.open({
        component: "k-form-dialog",
        props: {
          fields: {
            field: {
              type: "select",
              label: this.$t("modules.move.field"),
              options: target.fields.map((field) => ({ value: field.name, text: field.label })),
              required: true,
            },
          },
          value: { field: target.fields[0].name },
          submitButton: { icon: "parent", text: this.$t("move") },
        },
        on: { submit: ({ field }) => this.moveInto(module, target.api, field) },
      });
    },
    async moveInto(module, api, field) {
      try {
        await this.queuePageRequest(() => this.$api.post(api + "/fields/" + field + "/move", { id: module.id, ids: [] }));
        this.$panel.dialog.close(true);
        this.$events.emit("modules.moved");
      } catch (e) {
        this.handleError(e);
      }
    },

    changeSlug(module) {
      this.openModuleDialog("modules/change-slug/" + this.$api.pages.id(module.id), ({ id }) => {
        const expanded = this.expanded[module.id];
        delete this.expanded[module.id];
        this.expanded[id] = expanded;
        this.saveCollapsedState();
        this.pendingInsert = { id };
      });
    },

    async sortModule(module, direction) {
      const index = this.modules.findIndex((m) => m.id === module.id);
      const target = index + direction;
      if (target < 0 || target >= this.modules.length) return;

      const clone = [...this.modules];
      clone.splice(index, 1);
      clone.splice(target, 0, module);
      this.modules = clone;
      this.onSort();

      await this.$nextTick();
      const el = this.$el.querySelector(`[data-module-id="${module.id}"] .k-sort-handle`);
      if (!el) return;
      el.focus();
      el.closest(".k-module").scrollIntoView({ block: "nearest" });
    },

    onMove(event) {
      const { module } = event.draggedData;
      return event.from === event.to || (module.permissions.move && event.toData.accepts(module.template));
    },

    accepts(template) {
      return this.templates.includes(template) && !this.isFull;
    },

    onDragStart() {
      this.dragScrollShift = window.scrollY - this._scrollAtGrab;
      document.body.classList.add("k-modules-dragging");
    },

    onDragEnd() {
      this.dragScrollShift = 0;
      document.body.classList.remove("k-modules-dragging");
    },

    onDragChange(event) {
      if (event.moved) return this.onSort();
      if (event.added) return this.onDrop(event.added.element);
    },

    async onDrop(module) {
      const ids = this.modules.map((m) => m.id);
      try {
        await this.queuePageRequest(() => this.$api.post(this.fieldUrl + "/move", { id: module.id, ids }));
        this.$events.emit("page.sort");
      } catch (e) {
        this.handleError(e);
      }
      this.$events.emit("modules.moved", { parent: this.parent });
    },

    async onSort() {
      const ids = this.modules.map((m) => m.id);
      try {
        await this.queuePageRequest(() => this.$api.post(this.fieldUrl + "/sort", { ids }));
        this.$events.emit("page.sort");
      } catch (e) {
        this.handleError(e);
        await this.fetch();
      }
    },

    async toggleVisibility(module) {
      try {
        await this.queuePageRequest(() =>
          this.$api.post(this.fieldUrl + "/toggle-visibility/" + this.$api.pages.id(module.id), { hidden: !module.hidden }),
        );
        this.$events.emit("model.update");
        this.$nextTick(() => {
          const el = this.$el.querySelector(`[data-module-id="${module.id}"]`);
          if (el) el.scrollIntoView({ block: "nearest" });
        });
      } catch (e) {
        this.handleError(e);
        await this.fetch();
      }
    },

    remove(module) {
      this.openModuleDialog(this.$api.pages.url(module.id, "delete"));
    },

    queueChanges(moduleId, values, action = () => "save", language = this.$panel.language.code) {
      const key = moduleId + ":" + language;
      const queued = (this._queuedChanges ??= {});
      if (queued[key]) {
        Object.assign(queued[key], { values, action });
        return queued[key].request;
      }

      const entry = (queued[key] = { values, action });
      const flushed = new Promise((resolve) => (entry.flush = resolve));
      const requests = (this._changesRequests ??= {});
      const started = (this._changesStarted ??= {});
      const request = Promise.allSettled([requests[key], ...pageRequests]).then(async () => {
        const remaining = (started[key] ?? 0) + SAVE_INTERVAL - Date.now();
        if (remaining > 0) {
          await Promise.race([flushed, new Promise((resolve) => setTimeout(resolve, remaining))]);
        }
        delete queued[key];
        started[key] = Date.now();
        const changesAction = entry.action();
        await this.$api.post(
          this.$api.pages.url(moduleId, "changes/" + changesAction),
          changesAction === "discard" ? { cascade: false } : entry.values,
          { silent: true, headers: language ? { "x-language": language } : {} },
        );
        return entry.values;
      });
      entry.request = requests[key] = request;
      moduleRequests.add(request);
      request.finally(() => moduleRequests.delete(request)).catch(() => { });
      return request;
    },

    hasFailedSaves() {
      return !this.isHostLocked && Object.keys(this._failedSaves).length > 0;
    },

    flushChanges() {
      for (const entry of Object.values(this._queuedChanges ?? {})) entry.flush();
    },

    // Module changes are saved to each module's _changes version while typing,
    // then published/discarded when the parent page is saved/discarded.
    async onInput(module, values, remote = false) {
      if (!remote) this.$events.emit("modules.input", { ...this.eventPayload(module), values });
      delete this._merged[module.id];
      delete this._failedSaves[module.id];

      const data = this.fieldData[module.id];
      const isOriginal = (v) => JSON.stringify(v) === data.original;

      // The form shows these values right away. Saves are queued, so the
      // form would otherwise snap back to older values while typing.
      this.drafts[module.id] = values;
      const language = this.$panel.language.code;
      const key = module.id + ":" + language;
      this._draftSeq ??= {};
      const seq = (this._draftSeq[key] = (this._draftSeq[key] ?? 0) + 1);
      const settle = () => {
        if (this._draftSeq[key] !== seq || this.$panel.language.code !== language) return;
        delete this.drafts[module.id];
        this.notifyPreview();
      };

      try {
        const saved = await this.queueChanges(module.id, values, () =>
          isOriginal(values) ? "discard" : "save",
        );
        if (this.$panel.language.code !== language) return;
        // Commit local state only after the server accepts; otherwise a
        // 423 leaves the parent dirty with nothing the user can publish.
        const latest = this._merged[module.id] ?? saved;
        if (isOriginal(latest)) {
          data.values = latest;
          delete this.changes[module.id];
        } else {
          this.changes[module.id] = latest;
        }
        this.serverPendingIds = this.serverPendingIds.filter((id) => id !== module.id);
      } catch (e) {
        if (this._draftSeq[key] !== seq) return;
        settle();
        if (e?.response?.status === 404) await Promise.all([...fields].map((field) => field.fetch()));
        const exists = this.modules.some((m) => m.id === module.id);
        if (exists && this.$panel.language.code === language && !e?.details?.isLocked) {
          this.mergeValues(module, values);
          this._failedSaves[module.id] = true;
        }
        this.handleError(e);
        return;
      }
      settle();

      this.syncDirtyState();
    },

    mergeValues(module, values) {
      if (JSON.stringify(values) === this.fieldData[module.id]?.original) {
        delete this.changes[module.id];
      } else {
        this.changes[module.id] = values;
      }
      if (this.drafts[module.id]) this.drafts[module.id] = values;
      this._merged[module.id] = values;
      this.syncDirtyState();
    },

    saveMerged(language, ids = Object.keys(this._merged)) {
      for (const id of ids) {
        const values = this._merged[id];
        this.queueChanges(id, values, undefined, language)
          .then(() => {
            if (this._merged[id] !== values) return;
            delete this._merged[id];
            delete this._failedSaves[id];
          })
          .catch((e) => this.handleError(e));
      }
    },

    async settleChanges(action) {
      await Promise.allSettled(moduleRequests);
      if (action === "discard") this._failedSaves = {};
      const ids = new Set([
        ...Object.keys(this.changes),
        ...this.serverPendingIds,
        ...this.descendantPendingIds,
      ]);
      for (const id of Object.keys(this.changes)) {
        if (this._failedSaves[id]) continue;
        if (action === "publish") this.markPublished(id);
        else delete this.changes[id];
      }
      this.serverPendingIds = [];
      this.descendantPendingIds = [];
      for (const id of Object.keys(this._merged)) {
        if (!this._failedSaves[id]) delete this._merged[id];
      }
      this.syncDirtyState();

      await this.fetch();
      await this.loadFieldsBatch(
        this.modules.filter((m) => ids.has(m.id) && this.fieldData[m.id]),
      );
    },

    updateOriginals() {
      for (const [id, values] of Object.entries(this.changes)) {
        if (this.fieldData[id]) this.fieldData[id].original = JSON.stringify(values);
      }
    },

    markPublished(moduleId) {
      const data = this.fieldData[moduleId];
      const values = this.changes[moduleId];
      if (data && values) {
        data.values = values;
        data.original = JSON.stringify(values);
      }
      delete this.changes[moduleId];
    },

    needsFieldData(moduleId) {
      return !this.fieldData[moduleId] || this.fieldData[moduleId].stale;
    },

    currentValues(moduleId) {
      return this.drafts[moduleId]
        || this.changes[moduleId]
        || this.fieldData[moduleId]?.values
        || {};
    },

    // Field-scoped key — multiple modules fields dirty independently.
    // Never persisted: wrapContentRequest() strips it.
    dirtyParent() {
      if (!this.isViewField) return;
      this.$panel.content.merge({ [`_modulesChanged_${this.name}`]: String(Date.now()) });
    },
    undirtyParent() {
      if (!this.isViewField) return;
      const versions = this.$panel.content.versions();
      delete versions.changes[`_modulesChanged_${this.name}`];
      delete versions.latest[`_modulesChanged_${this.name}`];
    },
    syncDirtyState() {
      const hasChanges =
        this.serverPendingIds.length > 0 ||
        Object.keys(this.changes).length > 0 ||
        this.descendantPendingIds.length > 0;

      if (hasChanges) {
        this.dirtyParent();
      } else {
        this.undirtyParent();
      }

      if (this._lastReportedDirty !== hasChanges) {
        this._lastReportedDirty = hasChanges;
        this.$events.emit("modules.dirty", { parent: this.parent, dirty: hasChanges });
      }
    },

    handleDescendantDirty(parentApi, dirty) {
      const owner = this.moduleByApi(parentApi);
      if (!owner) return;

      const tracked = this.descendantPendingIds.includes(owner.id);
      if (dirty && !tracked) {
        this.descendantPendingIds = [...this.descendantPendingIds, owner.id];
        this.syncDirtyState();
      } else if (!dirty && tracked) {
        this.descendantPendingIds = this.descendantPendingIds.filter((id) => id !== owner.id);
        this.syncDirtyState();
        if (this.serverPendingIds.includes(owner.id)) this.fetch();
      }
    },

    // Collapsed state persists in localStorage per page + field name.
    async toggle(module) {
      const expand = !this.expanded[module.id];
      if (expand && module.hasFields && this.needsFieldData(module.id)) {
        await this.loadFieldsBatch([module]);
      }
      this.expanded[module.id] = expand;
      this.saveCollapsedState();
    },
    saveCollapsedState() {
      const ids = Object.keys(this.expanded).filter(
        (id) => !this.expanded[id],
      );
      localStorage.setItem(this.storageKey, JSON.stringify(ids));
    },
    loadCollapsedState() {
      try {
        const stored = localStorage.getItem(this.storageKey);
        return stored ? JSON.parse(stored) : [];
      } catch (e) {
        return [];
      }
    },
    async expandAll() {
      const toLoad = this.modules.filter(
        (m) => !this.expanded[m.id] && m.hasFields && this.needsFieldData(m.id),
      );
      await this.loadFieldsBatch(toLoad);
      for (const m of this.modules) {
        this.expanded[m.id] = true;
      }
      this.saveCollapsedState();
    },
    collapseAll() {
      for (const m of this.modules) {
        this.expanded[m.id] = false;
      }
      this.saveCollapsedState();
    },

    select(module) {
      this.selectedModule = module.id;
    },
    onClickOutside(e) {
      if (e.target.closest(".k-module")?.closest(".k-modules-field") === this.$el) return;
      if (e.target.closest(".k-dialog, .k-drawer")) return;
      this.selectedModule = null;
    },

    moduleByApi(api) {
      api = api?.replace(/^\//, "");
      return this.modules.find((m) => this.$api.pages.url(m.id) === api);
    },
    handleError(e) {
      if (e?.details?.isLocked) {
        // Reload like core's lock alert: brings in the lock prop, so
        // the form dims instead of silently reverting the edit
        this.$panel.view.reload();
        return;
      }
      // notification.error unwraps Error/RequestError objects itself
      this.$panel.notification.error(e);
    },
    // Kirby's preview view only reloads on content and model events. The
    // field's own api matches no view, so nothing else reacts to it.
    notifyPreview() {
      this.$panel.content.emit("save", {}, { api: this.fieldUrl });
    },

    eventPayload(module) {
      return {
        field: this.name,
        parent: this.parent,
        id: module.id,
        api: this.$api.pages.url(module.id),
        template: module.template,
      };
    },
  },
};
</script>

<style scoped>
.k-modules-list {
  display: flex;
  flex-direction: column;
  gap: var(--module-gap, var(--spacing-2));
}

/* Sortable won't drop into a list with any child element. */
.k-modules-validator:has(> .k-modules-list > .k-module) + .k-modules-empty {
  display: none;
}

.k-modules-footer {
  display: flex;
  justify-content: center;
  margin-block-start: var(--spacing-3);
}
</style>
