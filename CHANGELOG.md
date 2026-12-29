# Changelog

All notable changes to this module will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),

---

## [1.5.10] - 2026-12-29
### Added
- Account creation from the dashboard: page `/admin/dashboard/users/add` (route `vactory_dashboard.users.add`), linked from the list of the users as « Ajouter un compte », and route `vactory_dashboard.users.create` (`/admin/dashboard/users/create`, POST with a JSON body and the `X-CSRF-Token` header). Both need `administer users` or `manage dashboard users`, as the other user pages. Since 1.5.9 the webmaster role no longer has `administer users`, so it could no longer open the account creation form of the core (`/admin/people/create`); it creates accounts here (Redmine #73588).
- The form offers, and the server accepts, only the roles the user may manage, with the rules of 1.5.9: for a user without administrator role (`is_admin`), no administrator role, no role placed above all its roles, no role with a permission it does not have. Another role is refused (403) and no account is created; an unknown role gives a 400. An administrator gives every role (Redmine #73588).
- Checks: user name (4 to 60 characters, characters of the edit page, unique, case ignored, as in the core), e-mail (valid, unique), password of at least 8 characters. Without password, a random password is stored and the account gets the mail of the core for an account created by an administrator (`register_admin_created`, with a one-time login link); with a password, that mail is sent when « Notify user of new account » is checked. The constraints of the account entity apply too (required fields, password policy of the site, except on a generated password); the required text fields added to the accounts by the site (for instance first and last name) are asked by the form. If the mail with the link cannot be sent for an account without password, the account is not kept and the creation fails (500) with the reason; with a password, the account is created with a warning. The password is never sent back (Redmine #73588).
### Fixed
- The search overlay block of the front (plugins `vactory_search_overlay_block*`), copied by the block module into the `vactory_admin` theme when the theme was installed, no longer shows without style at the top of the dashboard pages: update 9974 disables, without deleting them, the blocks of `vactory_admin` with such a plugin; the same is done when `vactory_admin` is installed. The other blocks (Tabs…) do not change (Redmine #73590).

---

## [1.5.9] - Unreleased
### Security
- The search index of the dashboard has no public JSON:API route any more when `jsonapi_search_api` is installed: the dashboard reads the index in PHP. The routes of the other indexes do not change (#73191).
- The user pages of the dashboard (list, edit page, edit, delete) have their own permission, `manage dashboard users`; `administer users` still opens them. A user without administrator role (`is_admin`) only sees, edits and deletes the accounts that have none of these: an administrator role, a permission the user does not have, a role placed above all the roles of the user in the order of the roles (lower weight). Such an account is left out of the list and refused (403); user 1 is managed by an administrator only. Before, only the role named `administrator` was protected. Deleting several users deletes none of them if one is refused; deleting user 1 answers 403 (was 200) (Redmine #73563).
### Changed
- The webmaster role no longer receives `administer users` at the installation of the module (it gives the user forms of the core for every account); it receives `manage dashboard users`. Update 9973 removes `administer users` from the webmaster role and gives it `manage dashboard users`. A webmaster keeps managing, from the dashboard, the accounts described above; changing roles stays reserved to administrators, as before. An administrator is now user 1 or a user with a role marked as administrator (`is_admin`), instead of a user with the role named `administrator` (Redmine #73563).
### Upgrade
- A project that ships the webmaster role in its configuration (Features, `user.role.webmaster` in the config of a module) with `administer users` must remove that permission from it, else the next import gives it back; add `manage dashboard users` instead. A project whose `administrator` role is not marked as administrator (`is_admin`) must mark it, or its administrators can no longer change roles nor manage protected accounts from the dashboard (Redmine #73563).

---

## [1.5.8] - Unreleased
### Security
- The node edit and translation pages of the dashboard, and the save of an edit, require the update access to the latest revision of the node, in the language edited when the node has that translation, and the node must be of the content type of the route; the add page and the save of a new node require the create access to the content type, and the saved node is of the content type of the route (#73372).
- The save of a node only updates the paragraphs of that node: a block ID must be a top level paragraph of the node, and an item ID a paragraph nested in that block; another ID gives a new paragraph with the content sent. In a translation, a block that is not a paragraph of the node is left out (items without ID are created, as before). A block of a type without handler keeps the revision the node refers to (#73372).
- The uploads of the dashboard (file library of image fields, media files, images and documents) go through the upload handler of the core: file name sanitized as for the core uploads, the file belongs to the user who uploads it. The file library accepts the extensions `jpg jpeg png gif webp` (SVG no longer accepted) and images only; the media uploads take the extensions and the size limit of the source field of the media type, and images only for an image field. The name of the stored file comes from the uploaded file; the name given in the form names the media (#73372).
- The documents upload needs, for each file, the permission of the media type it creates (`create image media` or `create file media`; one of them opens the page and the upload), and gives the reason of each file refused (#73372).
- The save of a node edit checks and saves the same language: the `language` of the body, whatever the content type of the request, else the language of the URL; a body that is not JSON is refused (#73372).
- The file library lists no file of the private or temporary file systems (#73372).
- The search by path of the dashboard only returns a node the user may view (#73372).
### Fixed
- The file library and media lists bring `page` and `limit` back into range (page from 1 to 100000, limit from 1 to 100) instead of an error 500 for a limit of 0 (#73372).
- The bulk metatag update skips a node ID that is not a number instead of an error 500, and writes the metatags on the latest revision of the node, the one the edit page shows (#73372).
### Removed
- The services `vactory_dashboard.taxonomy_access_check`, `vactory_dashboard.bundle_access_check` and `vactory_dashboard.media_access_check`: their classes did not exist and nothing used them; the access checks of the routes are the classes of `src/Access` (#73372).

---

## [1.5.7] - Unreleased
### Security
- Dashboard API and helper routes, and the sitemap settings of the dashboard, now require the `access dashboard` permission; the node translation page of the dashboard also requires a permission on the content type, as the other node pages; the bulk metatag update only changes nodes the user may update (#73371).

---

## [1.5.6] - Unreleased
### Fixed
- The dashboard no longer fails when the `@twigComponents` Twig namespace is missing (declared by a theme of the project, not by the module: test stack, site without that theme): the users, search and close icons of the sidebar and of the header fall back on copies shipped by the module (`@vactory_dashboard/icons/`). A test checks that every `@twigComponents` template of the module has such a fallback (#73214).

---

## [1.5.5] - Unreleased
### Fixed
- Page editor: no JavaScript error on load. The rich text field and the media and file selectors no longer output an empty Alpine expression (`:required=""`, a syntax error) when the page gives no value; the single item form of a template is not built before a template is chosen; the template list no longer combines `x-if` and `x-for` on one element (the cards were rendered outside the loop); the hidden rich text form that the block form renders to load the editor assets is ignored by Alpine (`x-ignore`): its expressions (`item`, `field`, `fieldName`) have no scope there (#73137).
- The template list shows the default image of the module for a template without capture, instead of an image without source (#73137).
- Saving a page whose blocks miss optional keys (anchor title, title, spacing…, as the multiple widget sends them) no longer shows the PHP warning `Undefined array key` (#73137).

---

## [1.5.4] - Unreleased
### Fixed
- Config schema of `vactory_dashboard.global.settings` completed (menu, logo, languages, redirect after login, page speed and clear cache buttons) and added for `vactory_dashboard.advanced.support` (support contact): the settings saved by the forms are typed and checked. The forms save an empty logo or support image as an empty list (#73019).
- The edit pages no longer request an unreplaced token (such as `[vactory:site_logo]`, default of the Open Graph image) as an image: the Open Graph image preview only loads a URL, and a preview that fails to load is hidden instead of erasing the value. The node and page edit, translation, save and delete routes only match a numeric ID: another value gives a 404 instead of a PHP warning (#73024).
- The module installs on a site without search_api: the dashboard search index is optional config, installed when its modules and fields exist (search_api, media, webform, body field…). The modules the services of the module need are declared (`file`, `locale`, `node`, `path_alias`, `taxonomy`, `metatag`); the `vactory_admin` theme, required by the dashboard pages, is checked before the installation and installed with the module (#73024).
- Adding a term from the page of a content type creates it: the route called by the term modal ran the controller of the term add page, which created nothing. The term takes the current language when none is chosen (#73053).
- Deleting a single media from the media list works: it called a route that does not exist; it now uses the multiple delete route, with the same access check (#73053).
### Removed
- Unused `laodTaxonomies()` from the content type page (#73024).
### Changed
- The interface translations of the dashboard (page and API) are also open to the `translate interface` permission (translation of the interface), the right one; `administer content translation` (translation of content), required until now, still opens them. The sidebar link follows (#73053).
- Adding an interface translation without `source` (or with a source that is not a string, or translations that are not strings keyed by language code) gets a 400 with a message, instead of an error 500; nothing is written. An empty source is refused too: it was saved (#73147).
- Content type page without term: no JavaScript error on the list of terms (#73061).
- Interface translations: Enter leaves the field instead of saving a second time (one request per edit), and the save inserts or updates the row in one query: two simultaneous saves no longer fail with a duplicate key error (500) (#73061).
- The pages that read the CKEditor 5 instances (term, content, block and paragraph forms) no longer fail when no rich text editor is loaded (account without text format): the Save button of a term works again (#73061).
- Interface translations: editing or deleting a translation without `source` (or with a source, a context or translations of the wrong type) gets a 400 with a message, and nothing is written. Deleting answered 200 without deleting anything, editing answered 404 ("Source string not found") or failed (500). Editing without `context` edits the source string without context. Valid requests answer as before, an unknown source string included (edit: 404, delete: 200) (#73171).

---

## [1.5.3] - Unreleased
### Security
- Deleting a single node from the dashboard requires a CSRF token: the delete links built by the module carry it, a request without it is refused (403). The node must also belong to the content type of the request, and the user must be allowed to delete it ("delete own" only covers the user's own nodes) (#72459).
- Every write route of the module (POST or PUT: content, taxonomy terms, media, interface translations, content blocks and block regions, users, webform submissions, cache clear, logout) requires the `X-CSRF-Token` header, with the token of `/session/token`; a request without it is refused (403). The pages of the dashboard (theme `vactory_admin`) send it with their `fetch()` calls. Logout and the entity queue order save only accept POST. A taxonomy term is deleted only with the delete access, and edited only if it belongs to the vocabulary of the request, with the update access (#73018).
### Upgrade
- Code that calls a write route of the module outside the pages of the dashboard (custom script, other theme) must send the `X-CSRF-Token` header (value from `/session/token`), or it gets a 403; the logout route of the module must be called in POST (#73018).
### Fixed
- Sites without `content_moderation`: the node add and edit pages and the content listing no longer fail (`ServiceNotFoundException`); nodes are then not moderated (#72461).
- The content searches no longer fail without the `q` parameter: no query gives an empty list (content search) or the latest nodes of the bundle (cross content search, as with an empty query); the content search without bundle answers in JSON (#72461).
- The vocabularies of a content type are returned in JSON, instead of failing as a render array (#72461).
- Config schema of `vactory_dashboard.advanced.content_types`: the vocabularies and fetch limits per content type are sequences keyed by content type; the literal `[content_type_id]` key described none of the saved keys (#72461).
- The files sent by the settings forms (logo, user manual, support image) are saved as permanent files with a file usage (they appear in the file usage report and are protected from deletion); a replaced file loses its usage. Update 9972 does the same for the files already referenced by the settings. Sites built on the Vactory profile keep `system.file:temporary_maximum_age` at 0, so the cron never deleted these files there; only a project that changed this value could have lost them, and the update reports those (to send again) (#72460).

---

## [1.5.2] - Unreleased
### Fixed
- The dashboard (`/admin/dashboard`) no longer fails with a `TypeError` when the access checks remove every link of the main menu (a role that sees none of them): the sidebar then lists no page (#72701).

---

## [1.5.1] - Unreleased
### Fixed
- Drupal 11: the SSL domain settings form (`/admin/config/dashboard-settings/ssl-domaine`) no longer fails with an `ArgumentCountError`: it passes the typed config manager to `ConfigFormBase`, as Drupal 10.3+ expects (#72447).
- The dashboard general settings form also receives the config factory and the typed config manager (#72447).
- Drupal 11: the logo, user manual and support image uploads use the `FileExtension` and `FileSizeLimit` constraints; the `file_validate_*` validators are removed from Drupal 11 and made the upload fail (#72447).

---

## [1.0.0] - 2025-06-23 / 2025-06-26
### Added
- Added Preview button functionality.
- Enabled WYSIWYG support for long text fields.
- Supported checkbox input for dynamic fields.
- Implemented mobile version of the interface.
- Added custom 404 error page.
- Introduced FAQ field support.
- Supported file and remote video inputs for dynamic fields.
- Added button to preview Metatags.
- Added new permission: `Accéder au mode avancé`.
- Implemented node auto-save feature.

### Changed
- Improved layout and styling of the extended URL input field.
- Assigned default permissions (dashboard access, sitemap, media, etc.) to the `webmaster` role during `drush updb`.
- Enhanced sidebar performance by optimizing data loading.
- Fixed image input handling for dynamic fields.
- Resolved publishing and unpublishing issues for nodes.
- Optimized Redmine integration and configuration.
- Improved user listing display and filtering.
- Enhanced media add form with a loading state indicator.
- Replaced raw HTML tags in sidebar items with cleaner markup.
- Fixed errors related to content moderation states.
- Refactored module structure for better maintainability.
- Added a language column to the content types listing.
- Made the block form header sticky for better UX.
- Updated permission handling:
    - Now using `administer dashboard configuration`.
    - Removed deprecated permissions.  
      ([See commit](https://bitbucket.org/adminvoid/vactory8/commits/0c6566d91c1d3f23b79a0b7bacc05623f046f723))
---

