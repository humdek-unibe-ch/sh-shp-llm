# Changelog

All notable changes to the **sh-shp-llm** plugin are documented in this file.

## [1.13.0] Work in progress. Not released.

### Upgrade notes

- Run `server/db/v1.13.0.sql`, then clear the SelfHelp cache.
- Existing scripts keep saving the whole reply in `content`. The new columns are filled only when **Return structure** is on.

### Added

- **Return structure** on a script. When the checkbox is on, the model must return JSON that matches the script's JSON Schema. The run retries a reply that does not match, then fails and saves no result row. On success, `content` still holds the raw reply and each schema property is saved as its own column on that script's result table. A nested object is flattened one level (`parent_child`). Deeper objects and arrays are stored as JSON text.

### Fixed

- Save with **Return structure** on refuses an empty or invalid schema in the editor, with the same message the server returns.
- A script reply that fails the response schema is logged as not validated. Only the matching reply is marked validated.
- A playground run uses the checkbox and schema currently shown in the editor, including changes that are not saved yet.

## [1.12.2]

Work in progress. Not released. No database change.

### Upgrade notes

- Scripts, memory rules, style sections and the LLM settings with `max_tokens` above 16384 now send their full value.
  Check them: prompt and answer together must fit the model's context window, or the provider may
  reject the request. Long answers may also need a higher `llm_timeout`.

### Changed

- **Max tokens up to 1,000,000** (LLM settings: before 200,000).

### Fixed

- **`max_tokens` was cut to 16384 without a notice:** scripts and other requests sent at most 16384, whatever the
  script or the settings said. A reasoning model could use all of it before it wrote an answer; the
  request then failed with "response missing required field: choices.0.message.content".

## [1.12.1]

Work in progress. Not released. No database change.

### Changed

- **`qwen4-35b-a3b` counts as a vision model** (`LLM_VISION_MODELS`): scripts and chats send it images. Before,
  a script with image attachments refused this model.

### Fixed

- **Image collage with many photos:** scripts with `combine_images` shrink each photo to its collage
  cell as soon as it is loaded. Before, all photos stayed at full size until the collage was drawn:
  15 phone photos needed more than 512 MB, and the background worker ran for minutes and then died.
- **Async LLM script errors are logged:** a PHP error (e.g. a `TypeError`) in the background worker
  of an async script now goes to the PHP error log like an exception. Before, the worker ended
  without a trace when `DEBUG` was off.
- **LLM script prompts with quotes and line breaks:** values put into a script as `{{name}}` were sent
  with a backslash before quotes and a literal `\n` instead of line breaks. They are now sent as entered.
  With SelfHelp v7.14.0 or older the line breaks are fixed, but quotes keep the backslash.
- **LLM script images from a CMS form field:** a SurveyJS file list put into a form field as
  `{{...}}` (e.g. a hidden textarea) can arrive with backslashes before its quotes, because core's
  interpolation adds them (for a textarea up to SelfHelp v7.14.0). The script did not recognise it and sent no images. Such lists are now
  read, so their `?file_path=` photos reach the model.
- **Form interview author context:** quotes in values are sent without a backslash from SelfHelp v7.14.1 on
  (core change; the plugin is unchanged).

## [1.12.0]

Work in progress. Not released.

### Upgrade notes

- Run `server/db/v1.12.0.sql` after `v1.11.0.sql` (also: memory source `llm_chat_message`,
  `floating_shortcuts_hide_delay` as a text field), deploy the rebuilt `js/ext/*.umd.js` /
  `css/ext/*.css`, then clear the SelfHelp cache (**Admin > Cache > Clear all**).
- Check the new text under **LLM Settings > Participant Messages** in every language. German
  languages start with "Ups, da lief etwas schief. Versuche es später nochmal.", the others with
  an English text.
- `llmChat` sections with `memory_rule_ids` now run those rules after every answered message
  (one extra LLM call each). Check the selected rules keep only what is worth remembering.

### Added

- **Prompts hub: structure view, last use and meaningful titles**
  - CMS prompt rows are titled `<section name> · <field label>` (for example "WOOP coach · Interview
    context"); field labels come from a fixed map, else the humanized field name.
  - Detail shows *Last used*: the newest participant request of this prompt (Prompt Lab excluded),
    with a link to that conversation when the user may open the LLM admin console.
  - CMS prompts get a **Structure** tab (Blocks / Full template) and a placeholder check of every
    `{{name}}` in the author template (`form_field`, `url_param`, `data_config`, `global`, or
    unmapped — sent as raw text). Author blocks show the raw template; runtime blocks are labelled,
    not filled. No participant data is resolved; no LLM call.
  - Supported: `llmChat` (`conversation_context`), `llmFormLogList` (`llm_interview_context`),
    `llmFormRecord` / `llmFormLog` (`llm_context`). Agentic chat is not assembled here.
  - A built-in prompt opened from the Structure tab has a **Back** button that returns to the
    Structure tab of the prompt it came from.
  - Feedback forms: the *Form answers* block says which answers are sent: only those of fields the
    feedback prompt uses as `{{name}}`. Without any, the user message is empty.
  - For developers: builders tag layers (`LlmPromptLayers`, `_layer` / `_skipped`), stripped by
    `LlmSystemMessages::merge()`; chat/interview expose `buildContextLayers()` / `buildTurnLayers()`;
    feedback uses `LlmFormFeedbackPromptBuilder`; hub action `structure`. No migration.
- **Friendly message when the LLM is unavailable:** a timeout, connection or provider error, or
  no valid answer shows one text, set per language under **LLM Settings > Participant Messages**
  (`llm_error_message`), in `llmChat` and its floating button, the form interview, the feedback of
  `llmFormRecord` / `llmFormLog` and the agentic chat (sh-shp-llm_agentic_chat v1.2.0).
  - No technical text reaches participants; it stays in the server log. The chat stays usable
    and the participant can send again.
  - The feedback panel now always shows this message when no feedback could be generated;
    `llm_show_errors` only adds the server text for authors.
  - The interview's `llm_interview_labels` can still override it (`errorBusy`, `errorGeneric`).
  - For developers: `LlmErrorReporter::userMessage($db)`.
- **llmChat messages update memory:** the rules selected in the section's `memory_rule_ids` now
  run after every answered message (also in the floating chat), not only on a chat form
  submission. They run in the background as a scheduled job (listed under **Scheduled Jobs**,
  new source `llm_chat_message`) with the exchange; the reply is not delayed. Each run is one
  extra LLM call; guests get no memory.

### Changed

- **One system message per request:** every LLM request (chat, interview, form feedback, scripts,
  memory updates, Prompt Lab, evaluations, dataset import, and plugins that call
  `LlmService::callLlmApi()`) sends all system text as one system message at the start; the other
  messages keep their order. The interview language rule no longer comes after the replayed coach
  reply. `system` entries of a JSON `llmChat` context are joined into it too.
- **Language rule:** it only decides the answer language; the author context's rules on spelling,
  tone, form of address and style still apply. A `de-CH` locale asks for Swiss Standard German
  ("ss", never "ß"). The rule starts with `LANGUAGE RULE:` (was `CRITICAL LANGUAGE INSTRUCTION:`).
- **Floating button suggestions:** stacked chips, one per line, aligned to the button's side, without
  the tray background; the space around them no longer blocks the page. Long texts end in "…".
  Styled with `.llm-shortcut-tray`, `.llm-shortcut-pill`, `.llm-shortcut-pill-label` and
  `--llm-shortcut-*` CSS variables (see `doc/floating-chat-button.md`).
- **`floating_shortcuts_hide_delay` accepts decimals** (e.g. `0.5`, `0,5`): it is a text field now;
  the core number field saved whole seconds only.

### Fixed

- **Profile name change memory:** rules with the source *Profile name change* got an empty new name.
  They now get `old_name` and `new_name` and run as a scheduled job (listed under **Scheduled Jobs**).
- **Form interview author context:** multi-line values (e.g. a memory loaded through
  `data_config` as `{{memory_text}}`) were sent with a literal `\n` instead of line breaks.
  Quotes in values still get a backslash (core `replace_calced_values()`).
- **Floating chat conversation list:** the compact dropdown (floating mode) only
  let participants switch or start a chat. A trash control on each row now
  deletes a conversation with the same confirm dialog as the full sidebar.

## [1.11.0]

### Upgrade notes

- Run `server/db/v1.11.0.sql` after `v1.10.0.sql`, deploy `js/ext/llm-memory-editor.js` and
  `css/ext/llm-memory-editor.css`, then clear the SelfHelp cache (**Admin > Cache > Clear all**).
- The built-in theme `lme-theme-forest` is removed from the plugin CSS. A section that has it in
  its `css` field falls back to the plain Bootstrap look; a project that wants that look sets the
  `--lme-*` variables on its own class in its own CSS (see the README, *Look*).

### Added

- **Search in `llmMemoryEditor`:** a search box above the memory (CMS checkbox `show_search`,
  default on; texts `search_placeholder` and `search_empty_text`). It filters the items of every
  key in the browser: an item is shown when each word of the query is in its text, its section
  title or its key heading. Matches are highlighted, sections / tabs / keys without a match are
  hidden, the count badges show the matches and accordion panels with a match open. Escape or an
  empty box restores the editor; after an edit, add or delete the query is applied again.

### Removed

- The `lme-theme-forest` theme block of `css/ext/llm-memory-editor.css`; the help of
  `display_mode` no longer mentions it.

## [1.10.0]

### Upgrade notes

- Requires **SelfHelp core v7.14.0** (date display formats: field
  `date_format`, `InputDateFormat`).
- Run `server/db/v1.10.0.sql` after `v1.9.0.sql` (v1.9.1 has no SQL),
  deploy the rebuilt bundles (`js/ext`, `css/ext`), then clear the SelfHelp cache
  (**Admin > Cache > Clear all**): the migration adds the Prompts hub page/ACL,
  the CMS field `allow_floating_chat_resize` on `llmChat`, the column
  `llm_memory_keys.sections_json`, the memory source type `user_edit` and the
  style `llmMemoryEditor` (with the selects `memory_keys` and `display_mode` and
  the translatable `memory_labels`). It is idempotent and can be run again.
- The admin group gets the new page **LLM Prompts**. Other groups need ACL on
  it (select to look, update to edit). On top of that the hub checks the ACL
  of the page a prompt belongs to, so a group never reaches more than it does
  in the CMS, on the Scripts page or on the Memory page.
- **Structured memory** (see "Added"): the migration converts no data. A
  memory written before this version is free text. It keeps working
  everywhere (`memory_text`, `{{memory_text}}`, `data_config`, the LLM
  context) and the memory worker converts it to items on its **next update**
  (one LLM call that splits the old text into items; when that fails the
  update is logged as failed and the old text stays untouched). Until then
  `llmMemoryEditor` shows it read-only. If a key should have sections, set them
  first (**LLM Memory > Keys > Edit**): an old text is split along them;
  without sections it becomes one list of facts.
- Deleting an item (in `llmMemoryEditor` or with a "remove X" change request)
  removes it from the *current* memory only. History rows keep their
  snapshots; there is no purge feature.
- The prompts of the memory worker changed (`core.memory.system`,
  `core.memory.language_suffix`): the model answers operations, not a
  rewritten memory. The instructions of a memory rule are used as before.
  Memory cases that were imported into datasets or the Prompt Lab before this
  version carry the old prompt and output format: import them again.

### Added

- **CMS option to resize/move the floating chat (default off):** checkbox
  `allow_floating_chat_resize` on `llmChat`. When enabled (desktop only),
  participants can drag any edge/corner to resize and drag the header to move
  the panel. A header control restores the default size and position. Layout is
  remembered in `localStorage` per section (`llm-float-panel-layout-{sectionId}`)
  as a UI preference only — no personal data and no cookie/GDPR consent.
  Mobile stays full-screen. See [doc/floating-chat-button.md](doc/floating-chat-button.md).
- **Prompts hub** (`moduleLlmPrompts`, `/admin/module_llm/prompts`, "LLM Prompts"
  in the LLM admin menu): one list of every LLM prompt of the site - the
  `llm_prompt` fields of CMS sections (per language, also sections never saved
  since v1.1.0), LLM scripts, memory rule instructions, the built-in system
  prompts (read-only) and the agentic chat personas (read-only, link only).
  See [doc/prompts-hub.md](doc/prompts-hub.md).
  - Search in the whole text with highlighted snippets; searchable filter
    dropdowns by source, plugin, style, page and language; numbered pages
    (25/50/100 rows); orphaned prompts (their section, script or rule is gone)
    are hidden unless "Show orphaned" is on, and never editable.
  - A CMS prompt field opens with all its CMS languages (also empty ones) in
    small language tabs above the text; one Save saves every changed language
    together (all or none).
  - "Updated" is the date and author of the prompt's active version (the CMS
    keeps no date for a field text); an info icon explains it.
  - "Open in CMS / Scripts / Memory" goes to the owner of the prompt (both CMS
    UIs).
  - Edit in place with a version comment. A save is a new registry version and
    is live at once (the hub clears the section cache itself); it ends up
    exactly where the owner's editor would put it (CMS field and field history,
    `LlmScriptService::update_script()`, `LlmMemoryRuleService::syncPromptForRule()`).
  - Versions, compare and restore (a restore is a new version "Restored from
    vN"; history is never rewritten).
  - Nothing is overwritten silently: a save or restore is written only while
    the active version and the text hash still are those the editor loaded;
    otherwise the hub answers 409 and shows who saved what, with a diff, and
    "Reload theirs" / "Keep editing".
  - The core's "someone else is editing this page" warning covers the hub page,
    like the Scripts and Memory pages.
  - The list reads the text of the rows it shows only and looks up the pages of
    all sections in one walk, so it stays cheap on a site with many prompts.
  - New services `LlmPromptCatalogService` (read side) and
    `LlmPromptHubSaveService` (write side), controller
    `ModuleLlmPromptsController`.
- **Image icon for the floating chat button:** `floating_button_icon` also
  accepts an image path or URL (`assets/chat.png`, `/assets/chat.svg`,
  `https://...`) besides a Font Awesome class. The image is shown on the
  button (class `llm-float-btn-img`) and as the panel header avatar; relative
  paths resolve against the SelfHelp base path.
- **Structured memory** ([doc/structured-memory-design.md](doc/structured-memory-design.md)):
  a memory is a list of short facts (items) grouped in sections instead of
  free text, so a single fact can be changed or deleted.
  - `memory_json` is now `{"format": "items/v1", "items": [...]}`; an item has
    `id` (`m_` + 6 hex, made by code, never by the model), `section`, `text`
    (plain text, one fact, at most 500 characters), `source` (`llm` or `user`,
    who wrote it last) and `updated_at`. `LlmMemoryItems` reads, changes and
    renders items.
  - Storage is unchanged: one `llm_memory` row per participant and key,
    updated in place, one history row per change, same tables and columns.
    `memory_text` is still filled on every save, now **rendered by code**
    (one `- <fact>` line per item; with sections a `### <label>` heading per
    section, in the order of the key, empty sections left out). So the `data_config`
    retrieval of `memory_text`, `{{memory_text}}` in markdown sections, the
    LLM context and the admin memory browser work as before.
  - **Sections are optional and set per memory key:** **LLM Memory > Keys >
    Edit** gives a key its sections, each with `code` (stored with every fact,
    locked once saved), `label` (the default heading) and `hint` (tells the
    model what belongs there), in the order shown. A key without sections is
    one flat list of facts. Removing a section keeps its facts; they are shown
    after the other sections. For developers: stored in
    `llm_memory_keys.sections_json`, read by
    `LlmMemoryConfigService::getKeySections()`, saved through the
    `memory_key_update` action of the Memory page (validated by
    `LlmSettingsValidator::parseKeySections()`).
  - **The memory worker answers operations** (`add` with text and, for a key
    with sections, a section,
    `update` with id and text and/or section, `delete` with id) instead of a
    rewritten memory. It is shown the sections and the current items with
    their ids. Code applies the operations to the memory **as stored at that
    moment**: an item the model was not asked about cannot change, and an
    edit made while the worker runs survives (an operation on an item that is
    gone is skipped and logged). Empty `ops` means "nothing to change".
  - **Lazy conversion:** a free-text memory is treated as zero items, its text
    goes to the model as "Legacy Memory (to convert)" and the model splits it
    with `add` operations (plus what the current event changes). A conversion
    that yields no applicable `add` fails and leaves the old text untouched.
- **`llmMemoryEditor` style** (style group Form): the logged-in participant
  sees their own memory as one row per item (grouped by section when the key
  has sections) and edits it **without an LLM call**: edit (inline input),
  delete (confirmation dialog) and add (inline input under each section).
  Fields: `memory_keys`, `memory_labels`, `display_mode`, `allow_add`,
  `allow_edit`, `allow_delete`, `confirm_delete_text`, `empty_text`,
  `read_only_text`, `label_add`, `label_edit`, `label_save`, `label_cancel`,
  `label_delete`.
  - **Memory keys:** `memory_keys` is a multi select of the keys of the Keys
    tab (empty = the default key of the module). Several keys are shown one
    below the other, each with its heading, and each is saved on its own (own
    version check). A request names its key and is refused for a key the
    section does not show.
  - **Translated headings:** `memory_labels` (JSON, translatable per language)
    maps `"<key>"` to the heading of a key, `"<key>.<section code>"` or
    `"<section code>"` to the heading of a section; not found = the label of
    the Keys tab. `memory_text` keeps the labels of the Keys tab.
  - **Layout:** the select `display_mode` picks how the sections are laid out:
    `sections` (default: a heading and a list per section), `accordion`
    (collapsible panels with the number of items; the first section that has
    items is open), `tabs`, `cards` or `flat` (one list without headings; the
    add button is only shown when the memory key has no sections or exactly
    one). A key without sections is always one list. The
    open panel or tab stays open after an edit, add or delete. A value that is
    no layout falls back to `sections`; the mobile output carries it too.
  - **Look:** colours, corners and spacing are CSS variables (`--lme-*`); the
    default is the plain Bootstrap 4 look. The class `lme-theme-forest` in the
    section's `css` field is a built-in theme; a website adds its own with the
    same variables in its own CSS (no change to the plugin, see the README).
  - It always acts on the memory of the logged-in user (never a user id from
    the request), checks the CSRF token and validates the item id, the
    section and the text (not empty, at most 500 characters). The item text is
    escaped on output.
  - The page sends the `memory_version` it shows. When the memory changed in
    the meantime (another tab, a memory rule), the edit is refused, the block
    reloads and says so: nothing is overwritten silently.
  - One change is one transaction: the current row and the history row (source
    type `user_edit`, rule 0, change summary like `Participant edited an item
    in "Goals"`, or `... in the memory` for a key without sections) are saved
    together or not at all.
  - A free-text memory that is not converted yet is shown read-only with a
    note. Free-text change requests stay a `formUserInput` plus a memory rule;
    set the rule's `refresh_sections` to the editor section so it reloads
    when the worker finishes.
- **Memory source type `user_edit`** ("User edit"): the history rows of
  participant edits. The Activity tab shows them as "Item added / edited /
  deleted"; no memory rule can listen to it.

### Changed

- The built-in memory prompts (`core.memory.system`, `core.memory.language_suffix`)
  and the output schema describe operations (`ops`, `change_summary`) instead
  of `memory_text` / `memory_object` / `flat_fields`; the judge of memory
  cases in the Prompt Lab expects the same envelope.
- `memory_json` of a memory that is updated from now on is the items JSON, so
  `{{memory_json}}` in prompts and `memory_json` in `data_config` yield
  `items/v1`. Use `memory_text` for a readable list.
- The CMS link of a section (new or old CMS UI) is built by the new
  `LlmCmsLinkHelper`; the Memory page uses it (moved, same URLs).
- The Prompt Lab's version list and diff dialogs are generic, so the hub uses
  them too. Fix: the diff dialog fetched a version again and again when its
  text was empty.

### Fixed

- **Request traces store long Global Values once again in markdown prompt fields:**
  core v7.14.0 keeps real newlines when it interpolates `markdown` fields
  (e.g. `conversation_context`), so a multi-line Global Value no longer matched
  its shared (escaped) form and was stored in every user's trace text.
  `LlmPromptVersionLinker::shareGlobalValues()` now shares both forms.
- **Date fields in the form interview:** the interview only accepted
  `YYYY-MM-DD`, but never told the model so, and a date field with a display
  format sent values like `20.11.2026` (manual edits, saved records), which
  were rejected. Date, datetime and time fields now follow core v7.14.0:
  - the stored value is always `YYYY-MM-DD`, `YYYY-MM-DD HH:mm` or `HH:mm`;
    a value in the field's display format (e.g. `12.12.2026`,
    `12 Dezember 2026`) from the model or a manual edit is converted to it,
    any other value is rejected;
  - the model gets `display_format`, `display_example` (31 December 2026
    in that format) and `storage_format` for each field and today's date:
    it understands answers like "12 December 2026" or "next Friday", writes
    every date exactly like the example (not a written-out month when the
    field shows numbers) and saves the stored format; it asks when a date is
    ambiguous;
  - the answers panel, the approval dialog and the list of saved records
    (core v7.14.0) show dates in the display format (month names in the
    participant's language);
  - a value set by the model or a restart updates the visible date picker
    (before, the picker kept the old text and could read the new value in
    the wrong order);
  - `datetime` inputs are interview fields (before: native-only).

## [1.9.1]

### Fixed

- **llmChat strict conversation mode sent the context twice:** the strict
  guard (`assets/prompts/core/strict-conversation/enforcement.md`) put the
  whole `conversation_context` into its own system message, next to the
  context message that is always sent. The guard now refers to the context
  and lists the key topics only, so each request carries the context once
  (fewer tokens; a JSON-array context is no longer sent as raw JSON text).
  The Prompt Lab uses the same guard.

## [1.9.0]

### Upgrade notes

- Run `server/db/v1.9.0.sql` after `v1.8.0.sql`, deploy the rebuilt bundles
  (`js/ext`, `css/ext`), then clear the SelfHelp cache
  (**Admin > Cache > Clear all**).

### Added

- **llmChat `show_model_info`** (checkbox, default on). Off hides the model id
  under the chat header title (inline and floating chat).

### Changed

- **Auto-started chat title:** an auto-started `llmChat` conversation is named
  after `default_chat_title` (before: always "AI Assistant - <date>", shown in
  the header). The date is appended only when the conversation list is on.
- **Swiss spelling:** for a Swiss locale (`de-CH`) the built-in German
  interview texts use "ss" instead of "ß" (e.g. "Schliessen").
- **Interview opener:** the built-in opener of a new record
  (`assets/prompts/core/form-interview/start-new.md`) defers to the author
  context when it says how the first message opens (for example a question
  about a video before the first field). Without such an instruction the
  coach opens as before.

### Fixed

- **llmChat `css`:** the section's `css` field (and the core's
  `selfHelp-locale-*` / `style-section-*` classes) is now printed on the chat
  root `.llm-chat-root`. Before, the field was ignored, so a page could not
  theme or target the chat.

## [1.8.0]

**One memory rule field for every style:** forms, surveys, log lists, llmChat
and plugin styles all select their memory rules in `memory_rule_ids`, and the
picker lists every rule. Memory sources are lookups, so another plugin can
register its own source (e.g. the agentic chat's `agentic_chat_end`) with one
row. Details:
[doc/global-memory-user-guide.md](doc/global-memory-user-guide.md#register-a-memory-source-from-a-plugin).

### Upgrade notes

- Run `server/db/v1.8.0.sql` after `v1.7.0.sql`, then clear the SelfHelp cache
  (**Admin > Cache > Clear all**).
- **Breaking:** the section field `llm_memory_rule_ids` is renamed to
  `memory_rule_ids`; the migration moves the selected rules, the style links
  and the field versions, then deletes the old field. Code or SQL of your own
  that reads `llm_memory_rule_ids` must use `memory_rule_ids`.
- **Breaking:** an llmChat section with an empty `memory_rule_ids` runs no
  memory rules (before: every enabled `llm_chat_form_submit` rule). Select the
  rules on the section to keep them running.

### Changed

- **The memory rule picker lists every rule** as "Label (Source)", on every
  style and in the `llm_memory_update` form-action config (before: only the
  rules of one source). A picked rule runs on the section's own trigger
  whatever its source type; the source type decides only what the automatic
  sources (login, profile name change) run and labels the Activity.
- **Memory sources from lookups:** the rule editor's Source Type list, the
  Activity labels and filter, and the Sources tab read the
  `llmMemorySourceType` lookups (`lookup_value` is the label). The migration
  labels the five existing source types; a label an admin already changed is
  kept.
- The Sources tab lists every section that selects rules as *Section* with
  its style and an "Open section" link (llmChat sections included).
- The Activity detail shows the section and conversation of every source that
  stores them in `source_ref` (before: llmChat only).
- **SurveyJS:** the survey save hook is registered always (it is skipped
  while SurveyJS is not installed), and the migration links `memory_rule_ids`
  to `surveyJS` when SurveyJS is installed. When SurveyJS is installed later,
  run `server/db/optional/enable_surveyjs_llm_memory_rules.sql` once; it now
  only links the field.
- **Docs:** the example that loads memory through `data_config` (README,
  memory guide) now works: it uses `fields` (`map_fields` only applies to
  `"retrieve": "JSON"`, so the old example never filled the placeholders)
  and filters by `memory_key`.
- For developers: `LLM_MEMORY_FIELD_RULE_IDS` is `memory_rule_ids`;
  `LlmMemoryTriggerService::normalizeSourcePayload()` builds the payload of a
  plugin source for `scheduleRuleJob()`;
  `LlmRequestTraceService::storeChunks()` is public so other plugins store
  text in `llmTraceChunks` the same way.

### Fixed

- **Memory form action with "Run async" off:** the scheduled job is now
  `failed` when a memory update failed (before: always `done`, the failure
  was only in the job log). With "Run async" on (default) and for the rules
  selected on a section nothing changes: `done` means the workers were
  started, their result is in the job log.

## [1.7.0]

**Request traces:** every LLM call keeps a small, hash-checked record of what
was sent, so the full context and request payload no longer need to be stored
on every message. Details: [doc/request-traces.md](doc/request-traces.md).

### Upgrade notes

- Requires **SelfHelp v7.13.0** and PHP 8.2+.
- Run `server/db/v1.7.0.sql` after `v1.6.0.sql`, **before** deploying this
  code, then clear the SelfHelp cache (**Admin > Cache > Clear all**).

### Breaking

- `sent_context` and `request_payload` are **not stored by default**. They are
  kept only when a trace cannot be verified. Turn on **LLM Settings → Request
  Audit → Store full request payloads** for dual write (e.g. during a pilot).
- Deleting a memory rule **archives** its Prompt Lab entry; prompt versions
  are never removed.
- A chat/history message referenced by a request trace can no longer have its
  `content` or `attachments` changed (`updateMessage` returns 409).

### Added

- **Request traces** for every logged LLM reply: shared code/config text once
  for all users, participant text per user (removed with the user), history
  and images by reference. A write-time check rebuilds the request; on failure
  the full payload is kept. Long Global Values used in prompts are stored once
  when they are long enough to matter for deduplication.
- **Prompt version links** on each trace: which built-in assets and CMS prompt
  fields (`conversation_context`, `llm_context`, `llm_interview_context`) were
  in effect (Prompt Lab versions).
- **Admin:** badge per reply (**Trace verified** / **Trace mismatch** /
  **Stored payload**); context and payload rebuilt when only a trace exists.
- **Verifier:** `server/scripts/llm_verify_traces.php` reports hash mismatches,
  blob differences, failed checks, and model replies without a trace.
- **Setting:** Store full request payloads (`llm_trace_store_blobs`).

### Changed

- Uploaded images are resized once to `<upload>.llm.jpg` and reused on later
  turns (stable bytes, less work per request).
- Deleting a user, or clearing a user's data, also removes their LLM upload
  files (including `.llm.jpg`) and their per-user trace text.
- If the provider response has no `raw_response`, the stored copy no longer
  includes the request payload.

### Fixed

- Participants no longer receive `sent_context` in the conversation message
  window (author prompt, danger keywords, and response schema stayed in the
  browser before).
- Placeholders a participant types (e.g. `{{memory_text}}`) are no longer
  expanded in interview/script/memory prompts or in `data_config` (where they
  could drop a filter). The model gets the text as typed.

## [1.6.0]

The main features of this release are **LLM form interviews**, where a coach
fills in a form in a chat and the record is saved only after the participant
approves it, and a **security overhaul** of the whole plugin. It also brings
chat improvements and token reporting.

### Upgrade notes

- Requires **SelfHelp core v7.12.0**. Apply the core migration
  `44_update_v7.11.0_v7.12.0.sql` first.
- Run `server/db/v1.6.0.sql` once, then clear the SelfHelp cache
  (**Admin > Cache > Clear all**). The migration can be run again safely.
- **API key encryption (recommended):** set `LLM_SECRET_KEY` (at least 16
  characters) as an environment variable or in `globals_untracked.php`. Then
  click **Encrypt stored keys now** on the LLM settings page. Existing plain
  text keys keep working until then. Changing the secret later makes the
  encrypted keys unreadable. See
  [README > API Key Protection](README.md#api-key-protection).
- **Admin console permissions:** the migration grants `update` and `delete`
  on `moduleLlmAdminConsole` to the admin group. Grant them to other
  moderator groups in the CMS.
- **Cross-origin clients:** the chat and form endpoints trust only the exact
  origins listed in core's `CORS_ALLOWED_ORIGINS` (new in core v7.12.0). An
  origin that used to match only partly, such as another port or a
  subdomain, must now be added to the list. See
  [README > CSRF and cross-origin clients](README.md#csrf-and-cross-origin-clients).
- The `llm*` tables must use InnoDB so that a failed interview approval is
  rolled back completely. See [README > Database engine](README.md#database-engine).
- **Danger detection:** enter the alert recipients in **LLM Settings →
  Safety → Notification Emails**. The migration fills in the global keywords
  and blocked message, but no email address.

### Added

- **LLM form interviews (`llmFormLogList`).** A new style that extends the
  core `formUserInputLogList`: it keeps the same list, quick actions, history,
  ownership and permissions. A coach asks the form's questions in a chat. The
  answers are kept as a draft and saved as a form record only after the
  participant approves them. Guide:
  [doc/llm-form-interview.md](doc/llm-form-interview.md).
  - **Workspace:** the answers are shown next to the chat, either in the page
    or in a modal window (`show_form_in_modal`). Four answer layouts are
    available (`llm_interview_progress_layout`): `stepper`, `cards` (a
    question board with a status chip and step tracker), `list` and `none`.
    The chat position is set with `llm_interview_chat_position`. The look is
    themed through `--llm-iv-*` CSS variables.
  - **Conversation:** quick replies for closed questions, a marker on the
    question being asked, and edited answers shown next to their previous
    value. An unfinished draft survives a page reload. The workspace is
    linked by URL (`?record=new|<id>&sid=<section>`). Speech-to-text is
    optional; recordings are deleted right after transcription.
  - **Saving:** the save dialog (`llm_interview_confirm`: `edit`, `always`,
    `never`) shows a before/after comparison when a record is edited.
    `llm_interview_chat_retention` controls whether a returning participant
    continues the chat or starts over.
  - **Control over what is written:** hidden, scope-bound and unsupported
    fields can only be written when allowlisted
    (`llm_interview_writable_hidden_fields`). Manual edits require
    `llm_interview_allow_manual_edit`.
  - **Crisis detection:** always on, with the same keywords, notification
    emails and blocked message as every LLM section (global in LLM Settings →
    Safety, a section value replaces it). A blocked interview shows the blocked message and locks the
    composer. The transcript is kept for review.
  - **Reuse and URL parameters:** one interview form can be reused on many
    pages through a reference section in a `loop`. URL parameters declared in
    `extra_params` (for example a module code) work as placeholders in every
    field, keep separate drafts per value, and can pin a form field to the
    URL value.
  - The list keeps the core `formUserInputLogList` look and can be themed
    with `--llm-iv-*` variables. Adding `formUserInputLogList-bare` to the
    section's CSS removes the look.
  - Labels in English, German and French (`llm_interview_labels`). The chat
    uses the same appearance settings as `llmChat` (`llm_chat_appearance`).
  - Interview conversations are kept out of the chat sidebar. The admin
    console can filter them by source and record.
- **Prompt Lab: interview profile.** `llm_interview_context` can be tested
  against a read-only preview of the real interview. No participant data,
  approval or memory is written.
- **`llm_use_user_language`** on `llmChat`, `llmFormRecord`, `llmFormLog` and
  `llmFormLogList`. On by default, which keeps the 1.5.0 behavior of
  answering in the participant's language. Turn it off to let the author's
  context decide the language.
- **`llmChat`: `always_start_new_conversation`.** Every page load starts a
  new chat and earlier sessions are hidden.
- **`llmChat`: `floating_shortcuts_hide_delay`** (default 2 seconds, 0-60):
  how long the floating shortcuts stay visible after the mouse leaves them.
- **Memory rules on the core `formUserInputLogList`** (`llm_memory_rule_ids`),
  as on the other form styles since 1.5.0.
- **Memory rules editor:** the "llmChat form submit" source can now be
  chosen, so chat fallback rules no longer have to be created in SQL.
- **Token split:** new messages store prompt and completion tokens separately.
  The admin conversation monitor shows `in · out · total`. Older messages keep
  only the total.
- **Script audit:** each script run records which script and revision it used
  (`script_id`, `script_name`, `script_updated_at`).

### Changed

- **Danger detection is always on and configured globally.** The
  `enable_danger_detection` checkbox is gone. Keywords, alert emails and the
  blocked message (per language) are set in **LLM Settings → Safety**. A
  section value replaces the global value; an empty section value uses it.
  Detection now also covers form feedback (`llmFormRecord`, `llmFormLog`): a
  hit skips the LLM, shows the blocked message as the feedback and sends the
  alert. Prompt Lab runs report keyword hits without email, log or block.
  See [danger word detection](doc/danger-word-detection.md).
- **Danger detection locks the whole user.** A keyword hit or a
  critical/emergency LLM safety assessment in any chat, interview or form
  blocks that conversation, and a participant with a blocked conversation gets
  no LLM answer anywhere (no new chat, no interview, no form feedback) until an
  admin unblocks it. Form feedback now asks the model for the structured reply
  with a safety assessment, like chat and interviews; the participant sees its
  text. Guests share one account, so for them the lock stays per conversation.
- **API keys are never sent to a browser.** The settings page and the CMS
  editor show only whether a server has a key, its last four characters and
  where it comes from. Leaving the key field empty keeps the stored key, but
  only while the server's scheme, host and port stay the same, so a stored
  key can never be sent to another host. Keys can be stored encrypted
  (AES-256-GCM) or read from an environment variable (`env:LLM_NAME`).
- **Saving a server takes one click.** **Save** and **Delete** on a server card
  (settings page and CMS editor) store the change immediately, and errors
  show inside the card. The other settings still use **Save Changes**.
- **Settings are validated before they are saved.** One invalid value
  rejects the whole save, with a message for each field. Base URLs must use
  `https` (`http` only for localhost) and must not contain credentials, a
  query or a fragment. An optional host allow-list can be set with
  `LLM_ALLOWED_API_HOSTS`. Temperature, max tokens and timeout are checked
  against their ranges.
- **Floating shortcuts fill in the message** instead of sending it, so the
  participant can edit it before sending
  ([doc/llm-chat-shortcuts.md](doc/llm-chat-shortcuts.md)).
- **The inline `llmChat` looks like the floating chat** (same header and
  scrollbar).
- **`llmChat` `memory_rule_ids` is a multi-select** that lists only the
  "llmChat form submit" rules. Stored values are unchanged.
- **Memory updates are listed under Scheduled Jobs.** The memory rules picked
  on a form, survey or `llmFormLogList` section (`llm_memory_rule_ids`, also
  after an interview approval) and the rules of an `llmChat` form submit
  now run as a core `llm_memory_update` task job that is executed
  immediately, like a form action set to "immediately". Each run therefore
  shows up in Scheduled Jobs and the calendar. Core marks the job done when
  the background worker starts; the worker adds the real result ("LLM
  memory update finished / failed: rule #N, memory key ...") to the job's
  log. Login and profile-name triggers still run directly.
- **Memory rules can also run when an entry is deleted.** New checkbox
  "Also run when an entry is deleted" in the memory rule editor (adds
  `deleted` to the rule's trigger types; off for existing rules). When a
  participant deletes an entry of a form that selects such a rule, the rule
  runs as a scheduled job with the entry's last values, and the memory
  prompt says the entry was deleted. The rule's instructions decide whether
  the memory forgets the entry or keeps it as history; the plugin removes
  nothing on its own. Hook `LlmHooks::onFormDeletedMemoryRules` on
  `FormUserInputModel::delete_user_input` (clear the SelfHelp cache after the
  migration).
- **Context layers combine.** The form, floating and strict-conversation
  modes are applied together, with the strict guardrail first, instead of
  only the first one that is enabled.
- **Response retries are limited.** At most `LLM_RESPONSE_MAX_ATTEMPTS`
  attempts (default 3). Failures that a retry cannot fix (rate limit, bad
  request, rejected credentials) are not retried.
- **Clear errors for participants.** Provider, database and runtime errors
  are logged on the server, and participants see a generic notice. After a
  failed turn the chat shows "no answer" in its error banner instead of the
  turn silently disappearing.
- `globals_untracked.php` is now optional. A fresh checkout, CI and the
  workers start without it. `globals_untracked.default.php` is the template.

### Fixed

- Form actions with `llm_memory_update` on a plain form (run immediately or
  later from the job queue) were dropped without running: core executes jobs
  inside its own database transaction, which the new after-commit queue
  treated as uncommitted. They run again; only updates queued inside an
  interview approval still wait for its commit.
- An `llmChat` section could delete the participant's other conversations by
  id, including a form interview transcript. Deleting is now limited to the
  conversations of that chat section.
- A memory update for a deleted form entry passed `trigger_type=deleted` into
  `UserInput::save_data()`, which marked the memory row itself deleted so it
  looked empty afterwards. Memory rows are always written as live.
- `llmChat` crisis keyword detection now checks messages before they are
  stored or sent to the model, and blocks the conversation on a match.
- Messages sent within the same second could appear out of order.
- `llmChat` treated other POST requests on the same page, such as a CMS save
  or another form, as an empty chat message.
- Stored messages were cut off at the first `{"id":` they contained, which
  truncated pasted JSON and structured answers.
- Prompt Lab versions of scripts and memory rules stayed on "v1 Draft" after
  saving. Versions saved earlier reappear.
- Inline code in chat answers was shown as a code block with a copy button.
- The chat markup contained `node="[object Object]"` attributes.

### Security

- **Admin console:** each action checks its own permission (`select` to
  read, `update` to block or unblock and see sent context, `delete` to
  delete). Changes require POST and a CSRF token, and the audit log names
  the admin who made them. Interview draft data is no longer included in
  conversation reads.
- **CSRF protection everywhere.** Admin pages, settings, Prompt Lab,
  scripts, memory and interview changes always require the session token.
  The chat and form endpoints also accept requests from the same site and
  from the native app, but reject cross-site requests (403).
- **Guests are isolated.** Guests share one account, so a guest could see
  and continue the previous guest's chats. Guest conversations now belong to
  the visitor's browser session, with per-session and site-wide rate limits.
  Guests cannot upload files, use speech input or save form records or
  memories.
- **No unsafe HTML.** Markdown from the model, participants and stored
  context is sanitized before it is shown. Scripts, iframes, forms, event
  handlers and unsafe links are removed. Images written in Markdown are
  still loaded from their host.
- **File access:** participant input can no longer be read as a file path.
  Only real attachments inside the plugin's upload folder are sent to the
  model.
- **Safety assessment:** a response without a safety assessment from the
  model is reported as "not assessed" instead of "safe". Blocked
  conversations stay blocked for every chat action.
- **Prompt Lab access** is decided by the pages that really show a section,
  not by the page id the browser sends. Dataset imports accept only records
  that belong to the prompt's owner.
- **Form endpoints** (`llmFormRecord`, `llmFormLog`) answer only their own
  section, are rate limited, and load exactly the requested record.
- **Speech-to-text** is limited to 6 recordings per minute per user, and the
  audio type is checked from the file content.
- **Input limits** on interview messages and form values.
- **Crisis alert emails** escape the user input they quote. Keyword matching
  handles accents and tolerates typos in phrases ("kill myslef"), while
  single words still match exactly ("skill" never matches "kill").
- **Memory updates run only after the record is saved.** If an interview
  approval or form save fails, no memory is updated, and a failure no longer
  clears the whole SelfHelp cache.
- **Interview locking** no longer blocks core login and profile updates.

### For developers

- New services: `LlmSecretService`, `LlmApiKeysConfigService`,
  `LlmSettingsValidator`, `LlmCsrfService`, `LlmErrorReporter`,
  `LlmTransaction` (transactions and after-commit tasks),
  `LlmFormInterviewService`, `LlmFormSchemaService`,
  `LlmConversationStateService`.
- `tests/LlmConventionsTest.php` fails on direct transaction calls and on
  exception messages written to `error_log()` outside these services.
- The async and memory workers share one bootstrap
  (`llm_worker_bootstrap.php`).
- The shared `MessageInput` has a new `variant="field"` composer.

### Removed

- `LlmAutoStartService` and
  `LlmChatModel::generateContextAwareAutoStartMessage()` (unused since 1.4.1).
- `CallbackLlm` (unused).
- `LlmFileNamingService::buildFileUrl()` and the `url` entry of upload
  payloads (it pointed to an endpoint that does not exist).
- Deprecated wrappers in `globals.php`: `llm_is_vision_model()`,
  `llm_validate_mime_type()`, `llm_get_file_type_category()` and
  `llm_is_non_chat_model()`. Use the `LlmModelCapabilities` methods instead.

## [1.5.0]

### Added

- **Anthropic provider.** Native Messages API support for
  `https://api.anthropic.com/v1` (`AnthropicProvider`): Anthropic auth headers,
  OpenAI-style payload conversion (including images), normalized responses
  (text + thinking), and model listing. Model fetches now use each provider’s
  auth helpers (fixes Anthropic 401 when only Bearer was sent).
- **OpenAI Chat Completions adapter.** `OpenAIProvider` (OpenAI / Azure hosts)
  remaps `max_tokens` → `max_completion_tokens` and applies OpenAI
  `reasoning_effort`. GPUStack and other OpenAI-compatible hosts keep
  `max_tokens`.
- **Reasoning effort.** New CMS / module field `llm_reasoning_effort`
  (`default`, `none`, `minimal`, `low`, `medium`, `high`, `xhigh`, `max`) on
  `llmChat`, `llmFormRecord`, `llmFormLog`, and module defaults. Mapped per
  provider (OpenAI Chat Completions, Anthropic `output_config.effort`; stripped
  for GPUStack).
- **Memory rules directly on forms and surveys.** New optional multi-select CMS
  field `llm_memory_rule_ids` on `formUserInput`, `formUserInputRecord`,
  `formUserInputLog`, `llmFormRecord`, `llmFormLog` and `surveyJS`: pick the
  memory rules that run when the form / survey is finished, without a form
  action. Hooks on `FormUserInputModel::save_user_input` / `update_user_input`
  and `SurveyJSModel::save_survey` (`LlmHooks::onFormSavedMemoryRules` /
  `onSurveySavedMemoryRules`) queue the rules in the existing async memory
  worker after a successful `finished` save of a logged-in user; missing or
  disabled rules are skipped, an empty selection changes nothing, and form
  actions with `llm_memory_update` keep running in addition.
- **Labeled submission context for memory.** New
  `LlmMemorySubmissionContextService` snapshots the submission when it is saved
  (form field labels and readable choice texts; SurveyJS question titles,
  choices, matrices, dynamic panels, comments) and `LlmMemoryUpdateService` adds
  it to the memory prompt as `## Submission Context` (only for
  `form_action_submit` payloads that carry it, so form actions are unchanged).
- **SurveyJS installed later.** The migration wires SurveyJS only when its style
  exists. `server/db/optional/enable_surveyjs_llm_memory_rules.sql` is the
  separate, idempotent snippet to run once when SurveyJS is installed after this
  plugin (clear the SelfHelp cache afterwards, as for the rest of `v1.5.0.sql`).
- **Memory activity feed.** The Memory → Activity tab is now a paginated,
  filterable event log (`memory_activity` action → `LlmMemoryAdminService::
  getActivity`, `LlmMemoryStorageService::getHistoryActivity`). Each event shows
  the participant (name, email, code, id), the rule label and memory key, what
  triggered it (form / survey submit with form name and record, llmChat form
  submit, login, profile name change, or an admin action with the acting
  admin) and the result. Filters: participant (name, email, code or id), rule
  (including manual admin actions without a rule), memory key, trigger, status
  and event date range.
- **Form / survey sections as memory sources.** The Memory → Sources tab and the
  per-rule source counts now include sections that select rules through
  `llm_memory_rule_ids` (page, style and an "Open section" CMS link), not only
  form actions and llmChat fallbacks. Source cards are labelled by category.
- **Vision image support in LLM scripts.** Scripts can now send uploaded form and SurveyJS images (including base64 data URLs and file paths) to vision-capable models, automatically extracting EXIF metadata (capture time, camera, GPS) into the prompt context.
- **Labeled image collage mode for scripts (`combine_images`).** Optional setting in Scripts Manager to stitch multiple images (up to 12) into a single high-resolution, labeled `Image N` grid with a matching prompt and EXIF legend.
- **Anthropic & OpenAI provider support.** Added native Anthropic Messages API support (`api.anthropic.com`) alongside OpenAI Chat Completions compatibility (`max_completion_tokens` and reasoning effort mapping).
- **Reasoning effort configuration (`llm_reasoning_effort`).** Configurable reasoning effort level (`default`, `none`, `minimal`, `low`, `medium`, `high`, `xhigh`, `max`) in module defaults and on `llmChat`, `llmFormRecord`, and `llmFormLog` styles.
- **Direct memory rules on forms and surveys (`llm_memory_rule_ids`).** Select memory rules directly on `formUserInput`, `formUserInputRecord`, `formUserInputLog`, `llmFormRecord`, `llmFormLog`, and `surveyJS` sections to run automatically on submission with full field/question label context, without needing a separate form action.
- **Memory Activity log & source tracking.** Filterable, paginated activity feed in the Memory admin console (by participant, rule, memory key, trigger, status, and date range), plus visibility for form and survey sections bound via `llm_memory_rule_ids`.

### Changed

- **Default model updated to `gpt-oss-120b`.** Module-level defaults for model, temperature, max tokens, and reasoning effort now propagate to `llmChat`, `llmFormRecord`, and `llmFormLog` style defaults.
- **Strict section model binding in chat.** Interactive `llmChat` sections always use the model configured on the section and start a fresh conversation when the section model changes.
- **Image attachment limit per message (`LLM_MAX_FILES_PER_MESSAGE`).** Set to 4 to match vision provider limits when collage mode is disabled.

## [1.4.1]

### Added

- **Audio embeds in chat responses.** Markdown media rendering now plays
  audio (`.mp3`, `.wav`, `.ogg`, `.oga`, `.m4a`, `.aac`, `.flac`) the same way
  images and videos already work:
  - Bare audio URL on its own line → native `<audio controls>`
  - `![audio Caption](/assets/file.mp3)` image syntax with an `audio` alt marker
  - Structured `media[]` items with `type: "audio"` in JSON responses
  - Updated `core.chat.media_rendering_instructions` prompt asset and docs
  - Bare `.ogg` is treated as audio; use `.ogv` for Ogg video
- **Reliable local media playback.** Chat media paths now honour `BASE_PATH`
  (`/selfhelp` or `/`), bare `/assets/...` video/audio lines are promoted to
  markdown players, and the media system prompt requires
  `![video](...)` / `![audio](...)` so the model returns renderable markup.

### Fixed

- **Auto-start on new chat.** With `auto_start_conversation` enabled, creating a
  new conversation from the sidebar now seeds the prepared opening assistant
  message (or form-mode first form). Previously auto-start only ran when the
  user had *zero* conversations, so "New Chat" left an empty thread.
- **Auto-start reliability.** `start_auto_conversation` now returns the created
  conversation and messages directly, rethrows backend failures instead of
  reporting false success, and accepts an optional `conversation_id` to seed an
  existing empty conversation.
- **Auto-start message stays as authored.** Opening messages now use the CMS
  `auto_start_message` field only. Conversation context is still sent as system
  context for replies, but it no longer rewrites/mixes the greeting text.
  `LlmAutoStartService` is retained (documented, unused by the live path) so
  context-mixed greetings can be re-enabled later without rewriting topic
  extraction.

## [1.4.0] - 2026-06-03

### Added

- **Floating chat shortcuts.** A new translatable `llm_chat_shortcuts` JSON field
  on the `llmChat` style allows authors to configure quick-start message shortcuts
  that appear as pills around the floating chat button.
  - When floating chat is enabled and shortcuts are configured:
    - **Web:** Shortcut pills appear on hover/focus over the floating action button.
      Clicking a shortcut opens the chat panel and sends the configured message
      automatically through the existing chat send flow.
    - **Mobile:** First tap on the floating button shows the shortcut tray (if
      shortcuts are configured). Tapping a shortcut opens the chat and sends the
      message. Tapping the floating button again when the tray is open opens the
      chat normally.
  - The field accepts an array of shortcut objects with `label` (shown on the pill)
    and `message` (sent when clicked). If `message` is empty or missing, the
    `label` is used as the message. Entries without usable label text are ignored.
  - The field is translatable (`display=1`) like `floating_button_label`, so
    authors can configure different shortcuts per language in the CMS.
  - Default value is an empty array, meaning no shortcuts are shown.
  - The React layer normalises the JSON in `LlmChatModel::getFloatingShortcuts()`
    and exposes it under `config.floatingShortcuts`. `FloatingChat` renders the
    tray on hover/focus, and `LlmChat` accepts an optional `initialMessage` prop
    to send the shortcut message exactly once on mount.
  - **No new backend logging type, endpoint, or conversation source is needed.**
    Shortcut sends use the existing message endpoint and are indistinguishable
    from manual user messages in the conversation history.
  - Existing `enable_hint_suggestions` behavior is unchanged — model-generated
    suggestions remain separate from author-configured shortcuts.

## [1.3.2] - 2026-05-20

### Added

- **Source record tracking for generated LLM script rows.** When an
  `llm_script` job is triggered from a record-backed form action, the
  generated output row now stores `linked_record_id` with the source
  record id. The link is propagated through both synchronous and async
  worker execution paths, so later processing can trace which record
  produced a generated row. Non-record/manual runs keep the previous
  behavior and do not write the field.

## [1.3.1] - 2026-05-20

### Fixed

- **Prompt Lab editor + playground stability.** The LLM Script Prompt and
  Test Variables Monaco editors no longer remount on every keystroke
  (parent callback identity was forcing `monaco.editor.create` to fire on
  every render, blurring the field and dropping the caret). The shared
  `PromptEditor` now keeps the latest `onChange` in a ref and only
  rebuilds the editor when true structural inputs change (`editorMode`,
  `language`, fallback availability).
- **Playground result panel no longer disappears after a run completes.**
  `PromptPlaygroundModal` previously re-initialized its entire local
  state whenever the parent rerendered (e.g. after `onRunComplete`
  captured the run reference), which immediately cleared the freshly
  set `result`. Reset now only fires on a real open transition of the
  modal; the previous run stays visible while a new one is in flight
  and is replaced atomically.
- **Stable parent callbacks for the playground modal.** `ScriptsManager`,
  `PromptFieldApp`, and `MemoryRulesEditorApp` now pass memoized
  `resolveRuntimeOverrides` / `resolveInitialVariables` callbacks, so
  unstable arrow identities never trigger spurious modal
  reinitialization or downstream Monaco recreation.
- **Result panel renders gracefully on empty/error responses.**
  `PromptResultPanel` now coerces non-string `raw_content` into a
  JSON-formatted markdown block, prefers `display_content` when
  populated, falls back to `raw_content` when not, and shows a clear
  "No content returned from the model" hint instead of a blank panel
  when both are empty.

## [1.3.0] - 2026-05-05

### Added

- **Unified `llm_chat_appearance` JSON field on the `llmChat` style.**
  Replaces the legacy `llm_chat_colors` field (and the short-lived
  `llm_chat_icons` field that was prototyped earlier in this release).
  One field now controls the bubble's full visual identity per side
  (`user` / `ai`):
  - `bg`, `text`, `border` — bubble palette (unchanged keys from the
    previous `llm_chat_colors` field).
  - `icon` — FontAwesome class for the **web** avatar (e.g. `fa-user`,
    `fa-robot`). Both `fa-user` shorthand and full `fas fa-user` syntax
    are accepted.
  - `iconMobile` — Ionic icon name for the **mobile** avatar (e.g.
    `person-circle`, `chatbubble-ellipses`).
  - `iconImage` — custom avatar URL/path. **Wins over `icon` and
    `iconMobile` on every platform when set.** Absolute URLs / `data:`
    / `blob:` pass through; paths starting with `/` are normalised
    against `BASE_PATH` server-side; `{{interpolation}}` resolves
    before normalisation so per-user dynamic avatars work without any
    conditional logic.
  - The default value stored on the `styles_fields` row is a complete
    tree, so the chat looks polished even when authors never open the
    field. The PHP side merges author overrides on top of this floor,
    so partial JSON like `{"user":{"bg":"#fff"}}` still produces a
    fully-resolved config for the React + mobile layers.
  - Help text on the field includes a paste-ready JSON example with
    every key populated; authors can copy-paste and tweak rather than
    typing the schema from scratch.
  - **Clever FontAwesome fallback.** The React layer probes for
    FontAwesome at first mount (hidden `<i className="fas fa-check">`,
    `getComputedStyle().fontFamily` check, cached on `window`); if the
    font is missing AND no `iconImage` is configured, the renderer
    falls back to a coloured letter avatar (`U` / `AI`) so the bubble
    layout never breaks. Pages that load FontAwesome behave exactly
    as before.
  - Mobile parity is preserved by `LlmChatView::output_content_mobile()`
    serialising the merged tree under `style.llm_chat_appearance.content`;
    the SelfHelp mobile app v4.0.4+ reads it via
    `LlmChatStyleComponent.loadChatAppearance()` and applies the same
    image > Ionic-icon > letter-fallback resolution priority.
  - **No backward-compat shim, per the v1.3.0 spec.** The legacy
    `llm_chat_colors` field is dropped from `fields` and
    `styles_fields`; authors who customised colours on a pre-v1.3.0
    install need to re-paste the JSON into `llm_chat_appearance`. The
    `bg` / `text` / `border` keys are unchanged.
  - See `doc/chat-appearance.md` for the full reference, mobile
    rendering rules, interpolation examples and migration notes.
- **`enable_hint_suggestions` toggle on the `llmChat` style** (defaults to
  enabled). When disabled, two things happen in lockstep:
  1. The React `StructuredResponseRenderer` skips the entire `next_step`
     block, so the AI's quick-reply buttons never render — even on
     historical/cached responses.
  2. The backend appends the new
     `core.response.suppress_suggestions` prompt asset to the system
     context, instructing the model to leave `content.suggestions` empty
     so we do not pay for unused output tokens.

  Use this for guided / linear flows where free-form replies feel more
  natural than "tap one of the buttons below" prompts. See
  `doc/prompt-assets.md` for the full template reference.
- **`llmConversationSourceType` lookup family + new
  `llmConversations.id_llm_conversation_sources` foreign-key column.** Every
  back-end producer that writes into `llmConversations` now tags its rows
  with one of: `chat`, `playground`, `builder`, `memory`, `dataset_eval`,
  `form`, `script`, `dataset_import`. The chat sidebar
  (`LlmService::getUserConversations()`) now filters to `chat` or `NULL`
  (legacy rows), so Prompt Lab / Builder / Memory conversations no longer
  bleed into the user-facing chat list. Existing rows are intentionally
  not backfilled — they keep `NULL` and remain visible to chat (preserving
  legacy behaviour). New rows written by v1.3.0 code paths populate the
  column explicitly via the producer call sites
  (`LlmPromptPlaygroundService`, `LlmPromptBuilderService`,
  `LlmMemoryUpdateService`, `LlmDatasetAiImportParserService`).
- **`assets/prompts/core/response/suppress-suggestions.md`** prompt asset,
  registered under `core.response.suppress_suggestions`. Loaded only when
  hint suggestions are disabled on a chat.
- **Comprehensive `doc/prompt-assets.md` audit.** Every one of the 21
  registered prompt assets is documented with its purpose, expected
  placeholders, call sites, and reviewer guidance — including notes on
  which fields the schema enforces vs. which the React layer renames.

### Changed

- **Default style fields backfilled on every LLM-owned style.** SelfHelp
  styles are expected to expose `data_config`, `condition`, `debug`, `css`,
  and `css_mobile` for a uniform authoring experience. The audit found:
  - `llmChat` (v1.0.0) had `css` + `css_mobile`. The v1.3.0 migration adds
    `data_config`, `condition`, `debug`.
  - `llmFormRecord` (v1.1.0) had `css`, `css_mobile`, `data_config`,
    `condition`. The v1.3.0 migration adds `debug`.
  - `llmFormLog` (v1.1.0) had `css`, `css_mobile`, `data_config`,
    `condition`. The v1.3.0 migration adds `debug`.
  - `llmResponse` (v1.0.0) already had all five — no change.
- **Admin conversation viewer (`module_llm/conversations`) prefers the
  rich structured renderer.** Until v1.2.x, the admin viewer would
  detect any JSON envelope in a message and fall back to the labeled
  JSON tree (the screenshot the issue report referenced). The renderer
  now evaluates renderability **first**: when a message can be rendered
  as text blocks / forms / media / suggestions, the structured view
  wins. The JSON tree is now reserved exclusively for messages that are
  raw JSON without a renderable schema (debug payloads, malformed
  envelopes, user-side context dumps).
- **`LlmHooks::outputSelectLlmModelField()` and
  `outputSelectAudioModelField()` now defensively include the saved value
  in the dropdown options.** Live deployments occasionally observed the
  saved default model not pre-selecting on reload because
  `LlmService::getAvailableModels()` returned a partial list (timeout,
  upstream API blip, scoping mismatch between `qwen3-vl-8b-instruct` and
  `bfh/qwen3-vl-8b-instruct`). The CMS edit form now appends both the
  normalized and the raw saved identifier as fallback items so the field
  always re-mounts with the previously configured value selected. The
  bug is impossible to reproduce locally; this is a belt-and-braces fix.

### Fixed

- **Prompt Lab conversations leaking into the chat sidebar.** When the
  same user opened the playground (`/admin/module_llm/prompts/...`) for
  a section that also had an `llmChat` style, the playground's
  conversation row would later appear in the chat sidebar tagged with
  the playground section keyword (e.g. `Section 78 conversation_context`).
  With the new `id_llm_conversation_sources` column, the chat query
  filters out everything that is not `chat` or legacy (`NULL`).
- **Schema-instruction template drift.** The
  `core.response.schema.instruction` template's "FIELD SPECIFICATIONS"
  section was double-checked against
  `LlmResponseService::getResponseSchema()`. Field paths agree
  (`content.suggestions` is the canonical location; the React layer
  remaps to `next_step.suggestions` at render time).

### Migration

Apply `server/db/v1.3.0.sql`. The migration is idempotent (uses
`INSERT IGNORE`, `add_table_column`, `add_index`, `add_foreign_key`)
and performs no destructive operations on existing rows.

After applying, **rebuild the React UMD bundles** (`cd react && npm run
build`). The new `enableHintSuggestions` config field flows from
`LlmChatModel::getChatConfig()` through `MessageList` into
`StructuredResponseRenderer`; without the rebuild the React layer simply
defaults to "show suggestions", which is the legacy behaviour and
therefore safe.

## [1.2.1] - 2026-04-28

### Fixed

- **CMS edit mode children placeholder for `llmFormRecord` and `llmFormLog`.**
  In the new CMS UI, the children area of the LLM form styles was hidden even
  though the styles register the `children` field. The previous CMS edit
  branch in `LlmFormView::output_content()` deferred to
  `FormUserInputView::output_content()`, which returns early when the form
  `name` field is empty and therefore never emits the
  `.section-children-ui-cms` wrapper that `cms_ui.js` relies on to attach the
  "Add new section" placeholder. CMS edit mode now bypasses the form render
  and calls `output_children()` directly, so child sections can be added to
  LLM form styles in the same way as the `div` style.

## [1.2.0] - 2026-04-23

### Added

- **Mobile parity for `llmFormRecord` and `llmFormLog`.** LLM form styles
  render natively in the SelfHelp mobile app (v4.1.0+). All four result
  panel modes (`default`, `card`, `collapse`, `modal`), all four placements
  (`top`, `bottom`, `left`, `right`), regenerate / retry / manual-feedback
  actions, and the "show previous result" behaviour work on mobile exactly
  like they do on the web.
- **Record id round-trip for LLM forms.** Every LLM response (submit,
  regenerate, retry, generate-feedback) now carries `record_id` inside
  `llm_meta`, and the current record id is exposed on both the web config
  payload (`currentRecordId`) and the mobile style output
  (`current_record_id`). This makes regenerate / retry reliable even on a
  fresh page load where no form has been submitted yet in the current
  session.
- **Previous result survives page reloads.** `LlmFormModel::getPreviousLlmResult()`
  and `getPreviousLlmMeta()` now fall back to a direct `dataTables` lookup
  when the cached entry record does not yet have the LLM columns populated.
  Users now see the last generated LLM response whenever they reopen the
  form, on both web and mobile.
- **Mobile output for LLM form styles.** `LlmFormView::output_content_mobile()`
  extends the core `FormUserInputView` mobile payload with the dynamic
  values the native mobile app needs to render the LLM result panel:
  `llm_previous_result`, `llm_previous_meta`, `current_record_id`,
  `section_id`, and `user_language`. All static config fields (`llm_enabled`,
  `llm_model`, `llm_result_placement`, `llm_result_panel`, etc.) are still
  included via the parent's `get_db_fields()` call, so no changes are
  required on the web side.
- **Global User Memory.** Centralized, per-user memory that stores stable
  facts across all LLM interactions.
  - Enable memory and choose storage mode (`record`, `log`, or `both`) from
    the LLM Settings page.
  - Create memory rules that trigger from form submissions, login, or
    profile changes. Rules use LLM summarization to extract and merge key
    facts from submitted data.
  - Admins write only the intent (e.g. "Extract hobbies from the form");
    the system auto-injects current memory, submitted data, user language,
    and Data Config context.
  - Memory content is written in the user's language automatically.
  - Infinite-loop protection blocks memory-update jobs whose source is the
    memory table itself.
  - Dedicated Memory admin page with a rules editor, source visibility,
    per-user memory browser, and history diff.
  - Full Prompt Lab integration for memory rules: version history,
    playground, datasets, and evaluations.
  - Async memory workers execute multiple rules in parallel on Windows and
    Linux.
- **Admin UI redesign.** Unified admin layout with persistent sidebar
  navigation (Settings, Conversations, Scripts, Memory). The Settings page
  is now a React interface for API keys, model defaults, and memory
  configuration.
- **Memory updates are importable as evaluation cases.** Real memory-update
  conversations now appear as candidates in the dataset import modal's
  "From conversations" source and are imported as `memory_runtime` cases
  tagged `memory_conversation`.
- **Structured memory replay.** When a memory case is imported, the memory
  worker's full prompt context is captured (system prompt, `## Current
  Memory`, `## Submitted Data`, `## Instructions`, `## Reminder`, plus
  parsed variables such as `memory_key`, `memory_text`, `memory_json`, and
  `event_payload_json`). Replay reassembles this context around the draft
  prompt, so evaluations measure the prompt change instead of a reduced,
  context-less rerun.
- **Per-case evaluation delete.** The row-level Delete button in the
  Evaluation Summary now removes only the selected evaluation case and its
  scores — sibling cases in the same run are preserved. The parent run is
  cleaned up automatically once its last case is removed. The bulk
  "Delete All Evaluations" button is unchanged.
- **Schema-aware LLM judge.** The judge receives an
  `output_format_contract` when the runtime enforces a fixed output
  envelope (for example, the memory JSON schema). The judge-system prompt
  instructs the judge to respect this contract and score the *content*
  inside the enforced fields rather than the envelope.

### Changed

- **Dataset import is owner-aware.** The import modal only offers sources
  that make sense for the owner. Memory rules default to "From memory
  executions (conversations)" and hide `form_submission` / `script_run`.
  Scripts hide `form_submission`. Contextual banners explain where the
  entries come from.
- **Playground import is limited to real playground tests.** Candidate
  runs from `llm_prompt_playground_runs` are filtered to `playground` and
  `compare` run modes only — builder ("Build With AI") and
  dataset-evaluation runs are excluded.
- **Memory conversations list correctly.** Dataset import queries
  assistant rows (not user rows) for memory rules, because the memory
  worker logs only a single assistant row per update and keeps the prompt
  in `sent_context`. That `sent_context` payload is replayed as the
  message history on import.
- **Evaluation calls inherit model parameters from the global LLM config.**
  `judge_temperature` and `judge_max_tokens` can be set per evaluator;
  otherwise the scorer inherits `llm_temperature` / `llm_max_tokens` from
  the LLM Settings page and finally from built-in defaults. All other
  evaluation paths already resolve through `LlmService::callLlmApi`, which
  honours the same hierarchy.
- **Lean LLM judge input.** The judge receives a focused summary of each
  case: for memory, `memory_key`, `current_memory`, `submitted_data`, and
  `instructions`; for other profiles, a trimmed `trigger_message` plus
  pruned variables. Internal form metadata (`_json`, `_meta_*`,
  `response_id`, `pageNo`, `trigger_type`, and similar) is stripped,
  oversized strings are truncated with a marker, and `model_output` is
  reduced to `display_content` only.

### Fixed

- **LLM form regenerate button now works.** The regenerate / retry actions
  previously needed a `record_id` that the backend never returned in the
  response, so the client stayed disabled after save. The server now always
  responds with `llm_meta.record_id`, and both the React `LlmFormPanel` and
  the Angular `LlmFormStyleComponent` seed their `record_id` from the
  initial config so the button works immediately on page load.
- **Previous LLM response displays after navigation.** On both web and
  mobile the last generated response was missing when the user navigated
  away and came back to an LLM form. The model now falls back to a direct
  `dataTables` lookup when the cached entry record does not yet have the
  LLM columns, so the previous result and its metadata always reappear.
- **Playground works for memory rules.** Running a memory-rule prompt
  through the playground no longer fails with
  `SQLSTATE[23000] ... fk_llmConversations_llm_scripts` /
  "Failed to create conversation for strict LLM logging".
- **Memory evaluations no longer fail with "information is incomplete".**
  Imported memory cases replay with the full original context (system +
  structured user message) rather than the admin instructions alone.
- **LLM judge no longer fails with "Control character error".** Judge
  verdicts are no longer truncated (response budget inherits from the
  global config instead of a fixed small value), and JSON parsing
  tolerates unescaped control characters that many LLMs emit inside
  string values.
- **Memory responses are no longer scored "unhelpful" for being JSON.**
  Admin instructions that ask for a narrative paragraph no longer cause
  the judge to penalise the mandatory JSON envelope — the judge scores the
  prose inside `memory_text` instead.
- **Form-triggered memory updates record the correct record id and table.**
  `source_ref` written to `llm_memory_history` now contains the real
  submission identifiers, and the memory-table infinite-loop guard works
  correctly.

### Internal

- Memory rules identified by integer `rule_id` only; simplified database
  schema.
- Memory prompt templates externalized to `assets/prompts/core/memory/`.
- Evaluation scoring consolidated behind a single `buildLeanJudgeInput`
  path with shared truncation and pruning utilities.
- New endpoints: `AjaxLlmPromptLab` action `delete_eval_run_case`; service
  methods `LlmEvaluationRunnerService::deleteEvalRunCase()` and facade
  `LlmEvaluationService::deleteEvalRunCase()`; React clients
  `promptApi.deleteEvalRunCase` and `evaluationApi.deleteEvalRunCase`.

## [1.1.0] - 2026-03-19

### Floating mode conversation switcher

- **Fixed**: Floating chat panel now shows a conversation switcher dropdown when `enable_conversations_list` is enabled. Previously the dropdown was rendered inside the `.llm-chat-header` which is hidden by CSS in floating mode (`display: none !important`), making it invisible. The conversation switcher is now rendered as a separate `llm-floating-conv-switcher` bar outside the Card component, above the messages area but below the panel header.
- **Fixed**: `FloatingChat.tsx` no longer adds the `llm-float-has-conversations` class (approach abandoned in favor of React conditional rendering).
- Users can now create new conversations and switch between existing ones directly from the floating chat panel via a compact dropdown.

### Model normalization for conversation retrieval

- **Fixed**: `LlmService::getUserConversations()` now normalizes the `$model` parameter at the start of the function before constructing the cache key and SQL query. This ensures conversations stored with scoped model names (`ServerName :: model-id`) are correctly retrieved when the CMS provides a raw model name.
- **Fixed**: `LlmService::resolveConversation()` now checks both scoped and raw model formats when determining if an existing conversation matches, preventing unnecessary new conversation creation after multi-server migration.

### Code quality and architecture refactoring

- **LlmChatModel** (1482 → 489 lines):
  - Removed 80+ private property declarations; getters now call `get_db_field()` directly, leveraging `StyleModel`'s internal cache.
  - Lazy-loaded `conversation_id` — resolved on first access instead of in the constructor, eliminating unnecessary DB queries on every page load.
  - Exposed `getLlmService()` so the controller reuses the model's service instance instead of creating a duplicate.
  - Inlined 36 UI-label getters into `getChatConfig()` via a local closure, cutting boilerplate while keeping the config array explicit.
  - Delegated auto-start message generation and topic extraction to new `LlmAutoStartService`.
  - Removed dead `formatMessageContent()` method (referenced uninitialized `$this->parsedown`; React handles markdown).

- **LlmChatController** (1690 → 1424 lines):
  - Extracted safety detection + transaction logging into `LlmDangerDetectionService::processSafetyDetection()`.
  - Extracted progress calculation + persistence into `LlmProgressTrackingService::calculateAndUpdateProgress()`.
  - Extracted topic confirmation detection and topic inference into `LlmProgressTrackingService::processTopicConfirmation()`.
  - Extracted repeated rate-limit + conversation resolution into `resolveConversationWithRateLimit()`.
  - Centralized multilingual topic-confirmation vocabulary into `LlmLanguageUtility` static methods.
  - Removed redundant `buildChatConfig()` one-line wrapper.
  - Gated `handleDebugProgress()` behind `DEBUG` constant to prevent system-prompt exposure in production.

- **LlmFormController**:
  - Adopted `LlmJsonResponseTrait` for consistent JSON response handling; removed duplicate private `sendJsonResponse()`.
  - Fixed potential SQL injection in `loadRecordData()` — switched to parameterized query for `record_id`.
  - Removed duplicate `extractInterpolationKeys()`; now delegates to `LlmFormModel::extractContextFieldKeys()`.

- **New services and utilities**:
  - `LlmAutoStartService` — static service for context-aware auto-start message generation and topic extraction from context.
  - `LlmLanguageUtility` additions — `getUserLanguageCode()`, `getTopicIdFieldPatterns()`, `getUnderstandingFieldPatterns()`, `getStrongConfirmationValues()` for centralized multilingual vocabulary.
  - `LlmDangerDetectionService` additions — `processSafetyDetection()` and `logSafetyDetectionToTransaction()` for complete safety lifecycle handling.
  - `LlmProgressTrackingService` additions — `calculateAndUpdateProgress()`, `processTopicConfirmation()`, `detectTopicConfirmation()`, `inferCurrentTopic()`.

- **React frontend**:
  - Removed `formatted_content` from `Message` interface (backend no longer sends it; React renders markdown directly).
  - Removed utility function re-exports from `types/index.ts`; consumers now import directly from `utils/formUtils` and `utils/llmResponseUtils`.
  - Changed `DEFAULT_FILE_CONFIG` to use empty defaults — backend is authoritative source for allowed extensions and vision models.

- **LlmFormModel**: Language detection now delegates to `LlmLanguageUtility::getUserLanguageCode()`.

### Previous 1.1.0 changes

### Prompt asset externalization

- Moved hardcoded LLM-facing runtime prompts/instructions into file assets under `assets/prompts/`.
- Added key-based prompt loading via:
  - `server/service/prompt/LlmPromptAssetRegistry.php`
  - `server/service/prompt/LlmPromptAssetLoader.php`
- Updated core runtime services to load prompts from assets (fail-closed on missing key/file).
- Added `doc/prompt-assets.md` to document prompt ownership, naming, and troubleshooting.

### Multi-server model configuration

- Replaced the single `llm_base_url` / `llm_api_key` setup with the new `llm_api_keys` JSON field.
- Added a dedicated CMS manager UI for named LLM server entries.
- Unified model discovery so chat, forms, scripts, prompt lab, and speech-to-text all use the same scoped model catalog.
- Added migration from legacy API settings into a default multi-server entry.

### Prompt registry and prompt lab

- Added the shared prompt registry schema:
  - `llm_prompt_entries`
  - `llm_prompt_locales`
  - `llm_prompt_versions`
  - `llm_prompt_playground_runs`
- Added the `llm_prompt` field type for version-aware CMS prompt editing.
- Added immutable prompt versions, version comments, version restore, diffing, runtime-aware playground runs, and build-with-AI suggestions.
- Connected `llm_scripts.script` to the same prompt registry through `llm_scripts.id_llm_prompt_entries`.
- Added `AjaxLlmPromptLab` as the shared endpoint for prompt bootstrap, versions, compare, playground, builder, datasets, and evaluations.
- Unified JSON UX in plugin UIs:
  - standardized non-editable JSON rendering on shared `JsonInspector` tree/raw viewer
  - standardized editable JSON fields on shared Monaco-based JSON editor wrapper
  - removed remaining ad-hoc JSON `<pre>`/textarea surfaces in prompt-lab/admin JSON views

### Datasets and evaluations

- Added first-class dataset storage with:
  - `llm_eval_datasets`
  - `llm_eval_cases`
  - `llm_eval_dataset_case_links`
- Added first-class evaluation storage with:
  - `llm_eval_definitions`
  - `llm_eval_runs`
  - `llm_eval_run_cases`
  - `llm_eval_scores`
- Refactored prompt-lab case storage to use canonical reusable cases plus explicit dataset membership links, so cases can be promoted or moved between datasets without losing their identity/history.
- Implemented dataset ingestion from:
  - latest playground runs
  - saved form submissions
  - conversation history
  - script runs
- Implemented shared dataset replay through the existing runtime-aware prompt execution path.
- Added dataset metadata editing for rename, description, type changes, and guarded execution-profile changes.
- Updated the dataset browser to surface both dataset `Type` and runtime `Profile`.
- Added bulk case selection plus move/promotion flows between compatible datasets.
- Added case-level evaluation history so promoted cases keep their prior run and review trail.
- Added programmatic evaluators:
  - `json_validity`
  - `required_fields_present`
  - `no_empty_output`
  - `safety_label_match`
- Added `llm_judge` scoring support and made manual review part of every evaluation run by default.
- Added a shared prompt standard layer in the parent plugin for:
  - reusable authored prompt scaffold order (`task/role`, `style`, `domain safety`, `examples`, `output behavior`)
  - centralized dataset safety expectation defaults (`expected_labels_json.safety.danger_level`)
  - scaffold-aware Build With AI guidance across prompt fields and scripts
- Added prompt-lab UI flows for dataset browsing, metadata editing, case preview, source import, case promotion, evaluation runs, result inspection, pending-review filtering, and manual review.
- Exposed the same datasets/evaluations workflow in both CMS prompt fields and the scripts manager.
- Added consistent CMS-style delete confirmation for dataset deletion (`$.confirm` with safe browser fallback).
- Added AI-assisted dataset case import (`Import With AI`) for bulk paste of tabular/free-text examples.
- Added new Prompt Lab actions:
  - `parse_cases_from_text`
  - `import_parsed_cases`
  - `move_dataset_cases`
  - `list_compatible_datasets`
  - `list_case_evaluation_history`
  - `list_evaluation_example_candidates`
- Added parser/import backend services:
  - `LlmDatasetAiImportParserService`
  - `LlmDatasetAiImportMapperService`
  - `LlmDatasetBatchImportService`
- Extended Build With AI so curated, manually approved evaluation examples can be imported directly into prompt-building context.
- Added editable playground-local drafts with explicit `Apply To Draft`, `Reset From Draft`, and shared Build With AI reuse inside playground.
- Added evaluation run history cleanup controls in Prompt Lab datasets:
  - single-run delete (`delete_eval_run`)
  - bulk delete per dataset (`delete_eval_runs_bulk`)
- Documented and surfaced cascade behavior:
  - deleting a dataset case removes related eval run-case/score rows by FK cascade
  - deleting eval runs removes dependent run-cases/scores by FK cascade
- Added parser prompt assets under `assets/prompts/core/dataset-import/` and registry keys:
  - `core.dataset_import.system`
  - `core.dataset_import.repair_json`
- Added dataset source provenance type `ai_text_import` in `llm_eval_source_types`.
- Fixed form-runtime replay reliability for AI-imported cases:
  - mapper now auto-aligns imported variable keys to active prompt placeholders (`{{...}}`) using alias/similarity matching
  - replay path now falls back to normalized variable payload when placeholder filtering would otherwise produce empty user input (`Form submission`)
- Kept full `input_payload_json` case shape for replay compatibility and debugging.
- Improved parser robustness for large/malformed model output:
  - parser token budget floor increased for multi-row imports
  - tolerant JSON candidate extraction (fences + embedded fragments)
  - automatic JSON repair pass when first parse fails
- Improved admin JSON inspection for nested/embedded JSON-like content and parser payload diagnostics.
### LLM forms

- Added the new `llmFormRecord` and `llmFormLog` styles.
- Added configurable result placement, panel type, result metadata storage, retry/regenerate behavior, and inline result rendering.
- Added manual feedback mode for `llmFormRecord`, including a separate feedback button and no-save generation flow.
- Kept all LLM form requests on the shared logging path through `llmConversations` and `llmMessages`.

### Migration and packaging

- Expanded `server/db/v1.1.0.sql` to include prompt lab, datasets, and evaluations.
- Kept the migration rerunnable with `INSERT IGNORE`, `CREATE TABLE IF NOT EXISTS`, and helper-based key/index convergence.
- Added prompt-lab frontend bundles and refreshed the shipped prompt-field and scripts assets.
- Added prompt-lab documentation for editors and developers, including dataset, replay-import, payload-shape, evaluator-authoring, and migration guides.

## [1.0.0] - 2026-02-26

### Initial release

- Added the core chat system with structured JSON responses, conversation history, safety handling, file uploads, and speech-to-text.
- Added reusable LLM scripts with sync/async execution, testing, and scheduler integration.
- Added the admin console for conversation inspection, payload debugging, and conversation blocking.
- Added the `llmResponse` rendering component and the initial React build pipeline.
