# Changelog

Every change that reaches `main` adds a line under **Unreleased**. When a version is tagged, that section is renamed to the tag and becomes the GitHub release notes.

## Unreleased

## [2.0.0-beta.7](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-beta.6...2.0.0-beta.7) - 2026-12-31

### Fixed

- A signed-in user is built from each request's own token and kept for that request only, so a long-running worker (FrankenPHP worker mode) no longer keeps the user it first built for a username, with that token's id and roles, until it restarts ([#841](https://github.com/components-web-app/api-components-bundle/pull/841))

## [2.0.0-beta.6](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-beta.5...2.0.0-beta.6) - 2026-12-30

### Fixed

- A completed idempotency key whose first response was never recorded (a worker stopped after the commit, a failed recording, or a key completed before the upgrade) is replayed with its first status and the current resource once its lease would have ended, instead of answering 409 until it is purged ([#838](https://github.com/components-web-app/api-components-bundle/pull/838))

### Changed

- A repeat of a request with an `Idempotency-Key` gets the first response exactly (status, body and the headers that describe it), as the Idempotency-Key convention expects, instead of the first status with the resource as it is now, so an outcome that is not a resource, or an error answered after the write committed, replays too; a repeat that arrives before the first response is recorded is a 409 `idempotency_key_in_progress` with `Retry-After: 1`. `_acb_idempotency_key` gains `response_headers`, `response_body` and `responded_at`: generate and run a migration ([#836](https://github.com/components-web-app/api-components-bundle/pull/836))

## [2.0.0-beta.5](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-beta.4...2.0.0-beta.5) - 2026-12-30

### Fixed

- A new draft of a published component starts its own change history entry, so the first save after its draft was deleted no longer merges into the entry before the delete and loses that entry's last version ([#834](https://github.com/components-web-app/api-components-bundle/pull/834))

## [2.0.0-beta.4](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-beta.3...2.0.0-beta.4) - 2026-12-29

### Fixed

- A collaboration state create that loses a race for the same field is a 422 at `component` or `pageData`, as a repeat create is, and a write carrying `collaborationStates` that loses one is a 412, instead of a 422 with the database's error and no violation ([#830](https://github.com/components-web-app/api-components-bundle/pull/830))

### Added

- An unsafe API request from a signed-in user may carry an `Idempotency-Key` header: a repeat is answered from the first request's outcome, recorded in the same transaction as its write, and `GET /_/idempotency_keys/{key}` reports it; add the `_acb_idempotency_key` table with a migration and run `cwa:api:purge-idempotency-keys` on a schedule ([#831](https://github.com/components-web-app/api-components-bundle/pull/831))
- A change history entry can name who typed a save: with `change_history.contributors.public_key` set (and any `additional_public_keys`, for rotating), a write carrying a valid `X-CWA-Contributors` header signed by a trusted co-editing service records those users as the entry's `contributors`; a header that fails a check is a 400 with `reason: contributors_claim_refused` and writes nothing, and a contributor no longer stored is left out. New table `_acb_change_history_contributor`: generate and run a migration ([#829](https://github.com/components-web-app/api-components-bundle/pull/829))

### Changed

- `UPGRADE.md` names `@cwa/nuxt-tiptap` 0.1.0-alpha.14 as the first version that saves collaboration states on beta.2 and later ([#828](https://github.com/components-web-app/api-components-bundle/pull/828))

## [2.0.0-beta.3](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-beta.2...2.0.0-beta.3) - 2026-12-26

Updating from beta.2? Follow [UPGRADE.md](https://github.com/components-web-app/api-components-bundle/blob/2.0.0-beta.3/UPGRADE.md).

### Breaking

- A collaboration state's `component` is the component its IRI names, never that component's draft: an admin naming a published component that has a draft stores the state on the published component and sends the published component's version as `forVersion`; to store a state on the draft, name the draft's IRI ([#826](https://github.com/components-web-app/api-components-bundle/pull/826))

## [2.0.0-beta.2](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-beta.1...2.0.0-beta.2) - 2026-12-26

Updating from beta.1? Follow [UPGRADE.md](https://github.com/components-web-app/api-components-bundle/blob/2.0.0-beta.2/UPGRADE.md).

### Breaking

- A collaboration state records `forVersion`, the version of its component or page data it was made for: `POST` and `PATCH` on `/_/collaboration_states` must send it, equal to that resource's current version, or they are a 422 on `forVersion`. A draft of a published component holds its own state, deleted with the draft when it is published, instead of sharing the published component's. New nullable column `for_version` on the collaboration state table: generate and run a migration (`doctrine:migrations:diff`) ([#823](https://github.com/components-web-app/api-components-bundle/pull/823))

### Changed

- A `PATCH` on `/_/collaboration_states` that leaves `forVersion` out, or sends the value it already has, keeps the stored `forVersion`, so a collaborator can update its own state without claiming it matches the current content; a `POST`, or a `PATCH` of a state with none stored, must still send it ([#824](https://github.com/components-web-app/api-components-bundle/pull/824))

### Added

- A component's or page data's own write can carry `collaborationStates: {<field>: {state, htmlHash, version?}}`, write-only, for fields the same body writes: the states are saved in the same flush as the content, so both change or neither does; `version` is the state's expected version (absent to create it), and a mismatch refuses the whole write with the usual 412 ([#823](https://github.com/components-web-app/api-components-bundle/pull/823))

## [2.0.0-beta.1](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.82...2.0.0-beta.1) - 2026-12-22

The first beta. Updating from an alpha? Follow [UPGRADE.md](https://github.com/components-web-app/api-components-bundle/blob/2.0.0-beta.1/UPGRADE.md). During the beta the database structure can still change; any change that needs more than a generated migration comes with written steps there.

### Changed

- The README installs `^2.0@beta`

### Tooling

- The full mutation run is weekly instead of nightly, with a 90-minute limit; pull requests still mutate their changed lines ([#821](https://github.com/components-web-app/api-components-bundle/pull/821))

## [2.0.0-alpha.82](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.81...2.0.0-alpha.82) - 2026-12-22

### Added

- `GET|POST /_/change_history_entries/{id}/restore?version=before` (and `version: "before"` on the `restore_version` tool) restores how a resource was just before a change, so content whose history starts with an edit, such as fixtures or anything older than the history keeps, can be put back; a restore entry's `restoredFrom` names the `version` ([#819](https://github.com/components-web-app/api-components-bundle/pull/819))

### Changed

- `UPGRADE.md` gathers the steps from any 2.0 alpha to the beta ([#809](https://github.com/components-web-app/api-components-bundle/pull/809))
- `make:api-component` and `make:page-data` end by naming `cwa:api:generate-migration` ([#818](https://github.com/components-web-app/api-components-bundle/pull/818))

### Fixed

- A restore preview no longer lists a field kept only as a digest when it has not changed ([#819](https://github.com/components-web-app/api-components-bundle/pull/819))

## [2.0.0-alpha.81](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.80...2.0.0-alpha.81) - 2026-12-21

### Fixed

- The assistant's tools return the full link to a page or page data they create, with who can open a draft, and the site's address when they list or read pages and routes, so an assistant no longer makes one up ([#817](https://github.com/components-web-app/api-components-bundle/pull/817))

## [2.0.0-alpha.80](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.79...2.0.0-alpha.80) - 2026-12-21

### Added

- `cwa:api:generate-migration` writes a migration for the changes to your entities, as `doctrine:migrations:diff` does, with no `down()` and without asking anything, so a coding agent can run it ([#816](https://github.com/components-web-app/api-components-bundle/pull/816))

## [2.0.0-alpha.79](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.78...2.0.0-alpha.79) - 2026-12-20

### Added

- The security audit log list and its counts take `upTo` and `newerThan` (an entry's id), for paging that does not shift and for counting what is new ([#814](https://github.com/components-web-app/api-components-bundle/pull/814))
- User admins are told over Mercure that the security audit log has new entries: a private `CwaAuditLogUpdate` on the list's URL, at most one every 5 seconds, that names nothing ([#814](https://github.com/components-web-app/api-components-bundle/pull/814))
- `POST /_/audit_log_entries/export` downloads the matching entries as CSV, for a user admin who gives their password and second factor, and is recorded as `audit_log_exported` ([#814](https://github.com/components-web-app/api-components-bundle/pull/814))

### Fixed

- A form response leaves out the `value` of a field that contains a password field, such as a repeated password ([#815](https://github.com/components-web-app/api-components-bundle/pull/815))

## [2.0.0-alpha.78](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.77...2.0.0-alpha.78) - 2026-12-20

### Added

- The security audit log list takes several values for a filter (`event[]=`), new `source`, `clientAddress` and `userAgent` filters, `not[…]` to leave values out, and `q` to search ([#813](https://github.com/components-web-app/api-components-bundle/pull/813))
- `GET /_/audit_log_entries/counts` counts the matching entries over time, and by event, outcome, source, address and actor ([#813](https://github.com/components-web-app/api-components-bundle/pull/813))

## [2.0.0-alpha.77](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.76...2.0.0-alpha.77) - 2026-12-20

### Breaking

- `ComponentPosition::$componentGroup` can be null, for a position in the bin, and `component_group_id` is nullable. New columns `deleted_at` and `deleted_from_id` on the component position table: generate and run a migration (`doctrine:migrations:diff`) ([#811](https://github.com/components-web-app/api-components-bundle/pull/811))

### Added

- A bin for components removed from a page: `POST {position}/bin` takes a placement off its page and keeps it with everything inside, `POST {position}/restore` puts it back where it was or says why not in `reason`, and `GET /_/component_bin` lists what is there. `POST {component}/move` takes one to another place, and `DELETE` still deletes for good. Needs the publish permission ([#811](https://github.com/components-web-app/api-components-bundle/pull/811))
- `cwa:api:purge-bin` deletes for good what has been in the bin longer than `bin.max_age_days` (30 by default); run it on a schedule ([#811](https://github.com/components-web-app/api-components-bundle/pull/811))
- The change history records `bin` and `unbin` as their own kinds ([#811](https://github.com/components-web-app/api-components-bundle/pull/811))
- The change history list takes `values=false`, which leaves out each entry's `before` and `after` and names the changed `fields` instead, and returns `maxAgeDays`, the days a version is kept before the purge command removes it ([#810](https://github.com/components-web-app/api-components-bundle/pull/810))

### Changed

- A component with no title or other name is labelled in the bin and the change history with the first words of its text ([#812](https://github.com/components-web-app/api-components-bundle/pull/812))

### Fixed

- A position added in a component write with no component group is a 422 on `componentPositions[i].componentGroup` instead of a 500 ([#811](https://github.com/components-web-app/api-components-bundle/pull/811))

## [2.0.0-alpha.76](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.75...2.0.0-alpha.76) - 2026-12-20

### Added

- The assistant can change the title, meta description and own fields of a page or page data visitors cannot see, or any with the live changes permission (`update_page`) ([#808](https://github.com/components-web-app/api-components-bundle/pull/808))

## [2.0.0-alpha.75](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.74...2.0.0-alpha.75) - 2026-12-20

### Added

- The assistant can create any page data type the site has, such as an article or a product, with a draft route (`create_page_data`), list the types (`list_page_data_types`), and fill a component property with a draft (`add_component` with `pageData` and `property`) ([#806](https://github.com/components-web-app/api-components-bundle/pull/806))
- The assistant's `add_component` and `update_component` tools take `copyFiles`, which copies a file another component already holds into an upload field, up to 10 MiB a call ([#804](https://github.com/components-web-app/api-components-bundle/pull/804))
- The change history records a replaced, added or removed file under its upload field, with the stored path before and after; the restore preview lists it as not restorable (`not_kept`) ([#804](https://github.com/components-web-app/api-components-bundle/pull/804))

### Changed

- An account that may edit drafts but not publish is refused (403) when it puts a component in a position another one holds, gives a component an existing group it does not own, or edits or uploads to content scheduled to be published, with the reasons `publish_permission_other_position`, `publish_permission_other_group` and `publish_permission_scheduled`
- A component held only by a component that is not published is no longer readable by visitors, and unpublishing a component purges what it holds from the HTTP cache
- An assistant's write of a field the API marks read-only is refused by name instead of being ignored ([#806](https://github.com/components-web-app/api-components-bundle/pull/806))
- The assistant's `update_component` tool no longer requires `fields` ([#804](https://github.com/components-web-app/api-components-bundle/pull/804))

### Fixed

- Editing a component with its positions in the body no longer fails in the change history
- A layout, page or other dated resource that another write refers to by IRI keeps its created and modified dates, and is no longer saved again ([#807](https://github.com/components-web-app/api-components-bundle/pull/807))
- Moving a component with created and modified dates, such as a form, with `POST {component}/move` no longer returns a 500 ([#805](https://github.com/components-web-app/api-components-bundle/pull/805))
- An email verification link for a user with no verification pending is a 404, as for an unknown user, instead of a 500 ([#805](https://github.com/components-web-app/api-components-bundle/pull/805))
- Creating a site config parameter with no `key`, or an empty one, is a 422 on `key` ([#805](https://github.com/components-web-app/api-components-bundle/pull/805))
- A data URI upload whose MIME type contains a digit, such as `video/mp4`, is accepted ([#804](https://github.com/components-web-app/api-components-bundle/pull/804))

### Tooling

- A test lists who may use every API operation and route for each role, and fails when a new one has no expected access ([#805](https://github.com/components-web-app/api-components-bundle/pull/805))
- A Semgrep security scan runs in CI, with rules for a bare `no-store` response and for reading the client address directly ([#803](https://github.com/components-web-app/api-components-bundle/pull/803))
- Remove SymfonyInsight and Code Climate: their README badges and configuration ([#802](https://github.com/components-web-app/api-components-bundle/pull/802))
- CI workflows run with read-only permissions, give tokens only to the steps that use them, and pin actions to a commit ([#801](https://github.com/components-web-app/api-components-bundle/pull/801))

## [2.0.0-alpha.74](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.73...2.0.0-alpha.74) - 2026-12-19

### Fixed

- On API Platform 5.1, an operation with a separate `output` class no longer returns a 500 ([#800](https://github.com/components-web-app/api-components-bundle/pull/800))

## [2.0.0-alpha.73](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.72...2.0.0-alpha.73) - 2026-12-19

### Added

- Admin list filters, each taking one value and named in `search.mapping`: `routeStatus` on pages and every page data class (`live`, `scheduled`, `not_live`, `ended`, `no_route`, `public_without_route`, with the dates a route inherits from its ancestors; templates match none), and `accountStatus` (`active`, `unverified`, `disabled`) and `roleLevel` (the level of the roles a user reaches) on users. Page data and user classes get them from the bundle beside any parameter the class declares. No migration ([#799](https://github.com/components-web-app/api-components-bundle/pull/799))

## [2.0.0-alpha.72](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.71...2.0.0-alpha.72) - 2026-12-18

### Added

- Lists sort by more fields: pages and every page data class by `order[modifiedAt]` and `order[route.path]` (those with no route last in both directions), and layouts by `order[modifiedAt]` and `order[pageCount]`, the number of pages using the layout. Page data gets them from the bundle beside any sort the class declares, and each list names its sorts in `search.mapping`. No migration ([#798](https://github.com/components-web-app/api-components-bundle/pull/798))

### Fixed

- Lists of pages, page data, layouts and routes are ordered by `id` after any other order, so rows with the same value are no longer repeated or missed between pages of results ([#798](https://github.com/components-web-app/api-components-bundle/pull/798))
- The `change_history` configuration description says who may read and restore it ([#798](https://github.com/components-web-app/api-components-bundle/pull/798))

## [2.0.0-alpha.71](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.70...2.0.0-alpha.71) - 2026-12-18

### Fixed

- The upgrade steps for the `Cwa\ApiBundle` rename in 2.0.0-alpha.70 now include rewriting `_acb_form.form_type`, which holds the form type's class: `UPDATE _acb_form SET form_type = REPLACE(form_type, 'Silverback\ApiComponentsBundle\', 'Cwa\ApiBundle\') WHERE form_type LIKE 'Silverback%';` (backslashes doubled on MySQL and MariaDB) ([#796](https://github.com/components-web-app/api-components-bundle/pull/796))
- A form submit (`POST {form}/submit`) to a form that does not exist is a 404, as its `GET` and `PATCH` are, instead of a 201 with no form ([#796](https://github.com/components-web-app/api-components-bundle/pull/796))

### Tooling

- The MCP tests accept a refused tool call as a tool error, as API Platform 5.0.15 returns it, as well as a JSON-RPC error ([#797](https://github.com/components-web-app/api-components-bundle/pull/797))

## [2.0.0-alpha.70](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.69...2.0.0-alpha.70) - 2026-12-16

### Breaking
- The bundle is renamed, with no alias or compatibility layer for any old name (the Composer package is still `components-web-app/api-components-bundle`): the namespace `Silverback\ApiComponentsBundle\` is `Cwa\ApiBundle\`, the bundle class `SilverbackApiComponentsBundle` is `Cwa\ApiBundle\CwaApiBundle`, the extension `SilverbackApiComponentsExtension` is `CwaApiExtension`, the configuration root key `silverback_api_components` is `cwa_api` (and the tags `silverback_api_components.form_type` and `silverback_api_components.resource_changed_propagator` are `cwa_api.form_type` and `cwa_api.resource_changed_propagator`), the Twig namespace `@SilverbackApiComponents` is `@CwaApi`, the routes import `@SilverbackApiComponentsBundle/…` is `@CwaApiBundle/…`, and the attribute alias is `use Cwa\ApiBundle\Annotation as Cwa;` with `#[Cwa\Publishable]`, `#[Cwa\Uploadable]`, `#[Cwa\RoutePrefix]` and the rest, in the makers' output too. Tables (`_acb_*`), route names (`api_components_*`), API paths, serialization groups and cache tags are unchanged. To upgrade: replace `Silverback\ApiComponentsBundle\` with `Cwa\ApiBundle\` in code and `config/bundles.php` (`Cwa\ApiBundle\CwaApiBundle::class => ['all' => true]`), and `as Silverback;`/`#[Silverback\` with `as Cwa;`/`#[Cwa\`; rename the root key in `config/packages/silverback_api_components.yaml` (the file to `cwa_api.yaml`) and in any `prependExtensionConfig()`; change the routes import to `@CwaApiBundle/…`; drain every Messenger transport holding bundle messages (`PublishMercureUpdatesMessage`, `CheckContentHealthMessage`, `CheckUploadableHealthMessage`, `WarmHttpCacheMessage`) before deploying, since queued messages name the old classes; clear the application's cache pools; and rewrite the two columns that hold a bundle class name, the change history's `resource_class` and a form's `form_type` (a form using a bundle form type, such as `UserRegisterType`, otherwise fails on every request). On PostgreSQL and SQLite: `UPDATE _acb_change_history_entry SET resource_class = REPLACE(resource_class, 'Silverback\ApiComponentsBundle\', 'Cwa\ApiBundle\') WHERE resource_class LIKE 'Silverback%';` and `UPDATE _acb_form SET form_type = REPLACE(form_type, 'Silverback\ApiComponentsBundle\', 'Cwa\ApiBundle\') WHERE form_type LIKE 'Silverback%';` On MySQL and MariaDB, where a backslash in a string literal is an escape, double each backslash in the two `REPLACE` strings, e.g. `'Silverback\\ApiComponentsBundle\\'`. (use your own table prefix if it is not `_acb_`) [#793](https://github.com/components-web-app/api-components-bundle/pull/793)
- Every console command is renamed from `silverback:api-components:*` to `cwa:api:*`, and no old name is kept, including the `scan-orphaned`, `clean-orphaned` and `scan-orphaned-files` aliases (use `cwa:api:check-content-health` and `cwa:api:check-uploadable-health`): `silverback:api-components:audit-log:pseudonym` → `cwa:api:audit-log:pseudonym`, `silverback:api-components:check-content-health` → `cwa:api:check-content-health`, `silverback:api-components:check-uploadable-health` → `cwa:api:check-uploadable-health`, `silverback:api-components:delete-stored-files` → `cwa:api:delete-stored-files`, `silverback:api-components:form-cache-purge` → `cwa:api:form-cache-purge`, `silverback:api-components:generate-fixtures` → `cwa:api:generate-fixtures`, `silverback:api-components:imagine:generate` → `cwa:api:imagine:generate`, `silverback:api-components:maintenance` → `cwa:api:maintenance`, `silverback:api-components:prefix-page-ui-components` → `cwa:api:prefix-page-ui-components`, `silverback:api-components:prune-fixture-assets` → `cwa:api:prune-fixture-assets`, `silverback:api-components:purge-assistant-connections` → `cwa:api:purge-assistant-connections`, `silverback:api-components:purge-audit-log` → `cwa:api:purge-audit-log`, `silverback:api-components:purge-change-history` → `cwa:api:purge-change-history`, `silverback:api-components:purge-http-cache` → `cwa:api:purge-http-cache`, `silverback:api-components:purge-rendered-html` → `cwa:api:purge-rendered-html`, `silverback:api-components:refresh-tokens:expire` → `cwa:api:refresh-tokens:expire`, `silverback:api-components:user:create` → `cwa:api:user:create`, `silverback:api-components:user:forget` → `cwa:api:user:forget`, `silverback:api-components:user:reset-two-factor` → `cwa:api:user:reset-two-factor`, `silverback:api-components:warm-http-cache` → `cwa:api:warm-http-cache`. Deploy scripts, cron jobs and Kubernetes Jobs that call a command must change in the same deploy as the bundle update, because the old names no longer exist [#793](https://github.com/components-web-app/api-components-bundle/pull/793)
- Every bundle service id, parameter, tag and cache pool is renamed to `cwa_api.<area>.<name>`, with no alias for any old id: `silverback.api_components.*` (and the other `silverback.*` ids) is `cwa_api.*`, the filesystem services `api_components.filesystem.<alias>` are `cwa_api.filesystem.<alias>`, and the parameters `api_components.imagine_enabled` and `api_components.orm.manager_name.default` are `cwa_api.imagine_enabled` and `cwa_api.orm.manager_name.default`. The abstract parents a site may extend are `cwa_api.factory.user.mailer.abstract_email` (was `AbstractUserEmailFactory`), `cwa_api.attribute_reader.abstract` (was `AttributeReader`) and `cwa_api.event_listener.form.abstract_entity_persist` (was `EntityPersistFormListener`); FQCN aliases, API Platform providers and processors, actions and repositories keep their class names. To upgrade, replace every old id the application's configuration and code name, in particular: the user checker `cwa_api.security.user_checker` (in `security.firewalls.*.user_checker`), the assistant sign-in authenticator `cwa_api.mcp.sign_in.authenticator` (in a firewall's `custom_authenticators`), the refresh token handler `cwa_api.refresh_token.storage.doctrine` (`cwa_api.refresh_token.handler_id`), the Liip Imagine data loader `cwa_api.liip_imagine.binary.loader`, the HTTP cache purger `cwa_api.http_cache.purger`, the client address resolvers `cwa_api.security.client_address_resolver` and `cwa_api.security.client_ip_address_resolver` (`cwa_api.client_address_resolver`), the breach check client `cwa_api.security.breach_check_client`, the SSO HTTP client `cwa_api.sso.http_client`, the realtime hub alias `cwa_api.realtime.hub`, the cache pools `cwa_api.sso.jwks_cache`, `cwa_api.realtime.rate_limiter_cache` and `cwa_api.security.rate_limiter_cache` (in `framework.cache.pools`), the sub-request kernel `cwa_api.helper.access_controlled_sub_request_kernel`, and the tags `cwa_api.filesystem_adapter`, `cwa_api.filesystem`, `cwa_api.uploadable.url_generator` and `cwa_api.caller_scoped_state`. Two new aliases name what the extension used to resolve each time: `cwa_api.refresh_token.storage` (the configured `refresh_token.handler_id`) and `cwa_api.jwt_cookie_provider` (Lexik's cookie provider for `refresh_token.cookie_name`), and every argument the extension sets is now wired by name, so a site that replaced one of those arguments by its index sets it by its parameter name instead. The operation extra-property and context keys that carried the old prefix are renamed too (`silverback_draft_permission`, `silverback_publish_only`, `silverback_me`, `silverback_component_move`, `silverback_component_usage`, `silverback_download`, `silverback_upload` and `silverback_mercure_update` are `cwa_api_…`): a site that names one in an operation's `extraProperties` uses the class constant (`ContentWriteSecurityResourceMetadataCollectionFactory::DRAFT_PERMISSION_EXTRA_PROPERTY` and the rest) rather than the string [#794](https://github.com/components-web-app/api-components-bundle/pull/794)
- `silverback:api-components:stored-files:set-metadata` is removed; every site has run it ([#792](https://github.com/components-web-app/api-components-bundle/pull/792))

### Tooling
- The configurable trusted device lifetime test bounds the cookie expiry by the time before and after the request, so a slow runner no longer fails it ([#795](https://github.com/components-web-app/api-components-bundle/pull/795))

## [2.0.0-alpha.69](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.68...2.0.0-alpha.69) - 2026-12-16

### Breaking
- The bundle's normalizers and denormalizers no longer share priorities -499 and -498: each has its own priority between -500 and -390, in the order they ran before, so an application normalizer registered in that range may now run in a different order relative to them; give it a priority outside the range to keep its place ([#769](https://github.com/components-web-app/api-components-bundle/pull/769))
- The bundle's item read rule (`read_component` for a component, `read_routable` for a page or page data, after the load) applies to every operation, including one with its own `security`, which is ANDed with it; `RoutableResourceMetadataCollectionFactory` is removed, so `routable_security` is the read gate only and no longer applies to creating a page or page data, which the content write security alone decides: a site that set its own `routable_security` to restrict creation must express that in the publish permission instead. The rule is turned off only by `extraProperties: [Security\ItemReadAccess::OPT_OUT_EXTRA_PROPERTY => false]` on an operation or `#[ApiResource]`. `read_routable` of page data now needs `read_route` of its own route, so a manifest by UUID, a `path` header and a `/move` out of page data behind `route_security` are refused as its item read is. `RouteRepository::findByPageData()` is removed ([#771](https://github.com/components-web-app/api-components-bundle/pull/771))
- The bundle's exceptions with an HTTP status (an unparseable or disallowed request header 400, an authentication failure or disabled user 401, a failed purge 502) implement API Platform's `HttpExceptionInterface` instead of being prepended to `api_platform.exception_to_status`, so the bundle no longer re-adds API Platform's default exception statuses: an application that configures `exception_to_status` itself gets API Platform's own behaviour and lists any defaults it wants to keep ([#741](https://github.com/components-web-app/api-components-bundle/pull/741))
- `symfony/mercure-bundle` ^0.6 || ^0.7 (0.5 is dropped). The real-time channel's 1 second bound is now the hub's own: the bundle prepends a `cwa_realtime` mercure hub copying `mercure.hub_name`'s hub, else the application's default hub, with a scoped HTTP client (`timeout: 1`, `max_duration: 1`, `retry_failed: false`), and keeps the application's default hub the default; sites need no Mercure change. The new `realtime.hub` option names another hub instead, and the hub name `cwa_realtime` is reserved ([#742](https://github.com/components-web-app/api-components-bundle/pull/742))
- `src/` is layer first again: the `TwoFactor`, `Sso`, `AuditLog`, `ChangeHistory`, `Privacy`, `Realtime` (except the switchable mapping classes `ChangeHistory\Entity\ChangeHistoryEntry` and `Realtime\ApiResource\RealtimeEvent`) and `Security\{Session,Login,Password,Entity,Exception}` namespaces are split into `Action\<Area>`, `Entity\<Area>`, `EventListener\<Area>`, `Helper\<Area>`, `Exception`, `Validator\Constraints` and `Security` (authentication handlers and Security event listeners, `Security\Http`); the report records move to `Entity\Report`, `Utility\CallerScopedStateInterface` to `Mercure`, `Utility\ResidentMemory` to `Imagine`, `Utility\ApiResourceRouteFinder` to `Helper`; `TwoFactorResponses` is `Security\Http\ProblemResponses` and `TwoFactorRequests` is `Security\Http\AccountRequests`. Service ids, routes, tables and API contracts are unchanged ([#738](https://github.com/components-web-app/api-components-bundle/pull/738))
- A write's Mercure updates no longer cost the write anything: `PublishMercureUpdatesMessage` now carries the resource's IRI, class, identifier, topics, the deployment's server values, the signed-in writer's user id and the writer echo, and its handler does the anonymous read and the writer view. A message no transport is routed for is handled on `kernel.terminate`, after the response is sent (at once from the console). The bundle no longer dispatches a Mercure `Update` itself, so an application that routes `Symfony\Component\Mercure\Update` to an async transport routes `Silverback\ApiComponentsBundle\Message\PublishMercureUpdatesMessage` instead ([#753](https://github.com/components-web-app/api-components-bundle/pull/753))
- Every throttle goes through one `Security\AttemptLimiter` call with a `Security\AttemptPolicy` (limit, window, reason, message, fail open or closed); `Helper\Login\LoginAttemptCounter` and `LoginAttempt` are removed, and `FailedCodeLimiter`, `PasswordAttemptLimiter`, `SsoRateLimiter`, `EmailRequestLimiter` and `LoginThrottleListener` take the limiter. Limits, reasons, `Retry-After` and refunds are unchanged ([#748](https://github.com/components-web-app/api-components-bundle/pull/748))
- Every response to an API operation for a signed-in caller is `private, no-store`, whatever the resource class (a layout, a component group or an extension's resource included) and method, unless the operation sets the extra property `CacheHeadersEventListener::AUTHENTICATED_SHARED_CACHE_EXTRA_PROPERTY` to true; `http_cache.personalised_resource_classes` is removed ([#749](https://github.com/components-web-app/api-components-bundle/pull/749))
- The change history names nothing of the MCP tools, so it works with `mcp.enabled` off and the MCP packages absent: an assistant's restore rules are `Mcp\AssistantRestoreGuard`, a listener on the new `Event\ChangeHistoryRestoreEvent`, and a tool's reads and restore writes go through MCP decorators of the change history reader (now behind `ChangeHistoryReaderInterface`) and sub-request kernel; `Mcp\AccessControlledKernel` is `Helper\SubRequest\AccessControlledKernel` ([#752](https://github.com/components-web-app/api-components-bundle/pull/752))
- `silverback:api-components:deduplicate-file-info` and `Helper\Uploadable\FileInfoDeduplicator` are removed; every site has run it ([#761](https://github.com/components-web-app/api-components-bundle/pull/761))
- `CwaFixtureBuilder`, `LayoutBuilder`, `PageBuilder`, `PageDataBuilder`, `ComponentBuilder` and `GroupBuilder` are `final`, and the builders' accessors the load reads are `@internal`; the load itself moves into `Fixture\Load` (`ExistingContentResolver`, `FixtureRouteWriter`, typed specs, named phases), with the scaffold API, flushes and output unchanged ([#770](https://github.com/components-web-app/api-components-bundle/pull/770))
- The cross-site guard on the two-factor, sign-out everywhere, export, delete and forget routes is chosen by a route default (`CrossSiteGuard::JSON_ONLY_ROUTE_DEFAULTS`) instead of a list of route names, and `Security\Http\CrossSiteGuard` is the one reader of `Sec-Fetch-Site` for those routes, the provider link, unlink and reauthenticate requests and the real-time beacon; `CrossSiteRequestListener::ROUTE_PREFIX` and `ROUTES` are removed. `cross-site` is now matched in any case on every one of them, as the provider routes already did ([#773](https://github.com/components-web-app/api-components-bundle/pull/773))
- `POST /_/http_cache/purge` reads its body through an input DTO, so malformed JSON or an unknown key is now API Platform's 400 instead of a 422, and `null` or a string is its 422 with no violation; `HttpCache\ScopedPurgeRequest` is removed, and the tag rule is `Utility\CacheTag` ([#778](https://github.com/components-web-app/api-components-bundle/pull/778))
- `POST /_/http_cache/purge` with no body no longer purges everything: send `{"all": true}` to purge the whole cache, or `paths` and/or `tags` to purge only those; no body is API Platform's 400, and `{}`, `{"all": false}` or `all` beside `paths`/`tags` is a 422, so an empty request never purges all ([#791](https://github.com/components-web-app/api-components-bundle/pull/791))
- `purge-http-cache` purges everything only with `--all`; with no option, or `--all` beside `--tag`/`--path`, it exits 2 and purges nothing. Deploy scripts that call it to purge everything must change in the same deploy as the bundle update: an older bundle refuses the unknown `--all` option and the new bundle exits 2 without it, so a full purge in a deploy script fails either way if the two are updated apart ([#791](https://github.com/components-web-app/api-components-bundle/pull/791))
- `http_cache.warm_after_flush` is `http_cache.warm_after_purge`, with no alias for the old key; it still warms only after a purge of everything (`{"all": true}`, `--all`, a fixture load), never after a purge of paths or tags. `HttpCacheFlusher` is `HttpCachePurgeAll` (`canPurgeAll()`, `purgeAll()`, service `silverback.api_components.http_cache.purge_all`) and `HttpCacheFlushFailedException` is `HttpCachePurgeAllFailedException` ([#791](https://github.com/components-web-app/api-components-bundle/pull/791))
- The orphaned resource and orphaned file reports are one area, the health check: endpoints `/_/orphaned_resources`, `/_/orphaned_resources/scan` and `/_/orphaned_resources/delete` are `/_/content_health`, `/_/content_health/scan` and `/_/content_health/delete`, and `/_/orphaned_files…` is `/_/uploadable_health…`; configuration `orphaned_resources.notify.*` is `health_check.content.notify.*` and `orphaned_files.minimum_age`/`excluded_paths` are `health_check.uploadable.minimum_age`/`excluded_paths`, with no alias for the old keys; the commands are `check-content-health` and `check-uploadable-health`, keeping `scan-orphaned`, `clean-orphaned` and `scan-orphaned-files` as aliases; the classes move to `Helper\HealthCheck\Content` and `Helper\HealthCheck\Uploadable` (`OrphanedResourceDetector` → `ContentOrphanScanner`, `OrphanedResourceDeleter` → `ContentOrphanDeleter`, `OrphanedFileDetector` → `UploadableHealthChecker`, `OrphanedFileDeleter` → `UploadableOrphanDeleter`, `StoredFile*` → `Uploadable*`), the messages are `CheckContentHealthMessage` and `CheckUploadableHealthMessage`, the API resources `ContentHealthReport`, `ContentOrphanDeletion`, `UploadableHealthReport` and `UploadableOrphanDeletion`, the validators `Validator\HealthCheck\*`, the email template `emails/content_orphans_changed.html.twig`, and the services `services_health_check.php`; database tables are unchanged ([#791](https://github.com/components-web-app/api-components-bundle/pull/791))
### Changed
- The manifest's component tree is loaded by a read decorator, `ManifestTreeStateProvider`, after the manifest's security check, instead of by `ResourceManifestNormalizer`, which takes no arguments; a refused manifest loads no tree ([#763](https://github.com/components-web-app/api-components-bundle/pull/763))
- Every bundle normalizer has its own priority, in the order they ran before, and the collection, embedded route, page UI component, rich text and nested write (de)normalizers name the classes they support instead of `object`, so the serializer no longer asks them about every other class ([#769](https://github.com/components-web-app/api-components-bundle/pull/769))
- A manifest carries `manifest:<layout IRI>` for each layout it lists, and a write inside a layout purges that one key instead of loading every page using the layout to purge each page's key ([#774](https://github.com/components-web-app/api-components-bundle/pull/774))
- The HTTP cache warm finds which resource a manifest IRI names, and builds the route and manifest IRIs, from API Platform's router and IRI converter (`HttpCache\Warm\WarmResources`) rather than hard-coded `/_/…` prefixes; `ModuleRequestHeaders::preload()` takes the resource type, and `isPageData()`, `routeIriPrefix()` and `manifestIri()` are removed ([#775](https://github.com/components-web-app/api-components-bundle/pull/775))
- The real-time channel's request checks (cross-site text 403, then 413, 415 and 422) are all made by `RealtimeEventRequest::fromRequest()`; `RealtimeEventStateProcessor::CROSS_SITE_MESSAGE` is now `RealtimeEventRequest::CROSS_SITE_MESSAGE`. Responses are unchanged ([#776](https://github.com/components-web-app/api-components-bundle/pull/776))
- What a resource is tagged with is built by the stateless `HttpCache\HttpCacheTags`; `HttpCachePurger`'s constructor is now `(HttpCacheTags, ?PurgerInterface, ?CwaCollectorData, ?LoggerInterface)`, and `http_cache.purge_rendered_html_classes` reaches the `silverback.api_components.http_cache.tags` service. `PublicContentPurger` runs from its own Doctrine listener (`PublicContentPurgeListener`) rather than from `PropagateUpdatesListener`, whose constructor loses its `$publicContentPurger` argument. Purges are unchanged ([#777](https://github.com/components-web-app/api-components-bundle/pull/777))
- The audit log and change history queries are in their entities' Doctrine repositories, `Repository\AuditLog\AuditLogEntryRepository` and `Repository\ChangeHistory\ChangeHistoryEntryRepository`, the user erasure's and the personal data export's change history query included; the writers, readers, purgers, `UserErasure` and `PersonalDataExport` keep only their logic. SQL, query counts and responses are unchanged ([#780](https://github.com/components-web-app/api-components-bundle/pull/780))
- `Page`, `ComponentGroup`, `ComponentPosition` and `Layout` name their repositories (`PageRepository`, new, and the existing `ComponentGroupRepository`, `ComponentPositionRepository` and `LayoutRepository`) as `repositoryClass`, so `getRepository()` returns them; the route list, route security, page data and idle timeout queries move into `RouteRepository`, `PageRepository`, `AbstractPageDataRepository` and `SiteConfigParameterRepository`, with the same SQL and query count ([#782](https://github.com/components-web-app/api-components-bundle/pull/782))
- `generate-fixtures` leaves the local asset store's prune policy to a `Fixture\Asset\FixtureAssetPruner` static `plan()`, and `doctrine/doctrine-fixtures-bundle` and `symfony/maker-bundle` are listed in composer `suggest`, and `delete-stored-files` describes itself as an operational tool; what is deleted and kept is unchanged ([#786](https://github.com/components-web-app/api-components-bundle/pull/786))
- The user associations of two-factor recovery codes and passkeys, provider identities, change history entries and assistant connections and allowed hosts are pointed at `user.class_name` by `doctrine.orm.resolve_target_entities`, which the bundle prepends for `AbstractUser`, replacing four `loadClassMetadata` listeners; the schema is unchanged ([#739](https://github.com/components-web-app/api-components-bundle/pull/739))
- The access token refresh checker takes lexik's key loader, signature algorithm and clock skew by argument name from lexik's service and parameters, instead of reading lexik's provider definition by position ([#740](https://github.com/components-web-app/api-components-bundle/pull/740))
- Every cap on an anonymous response's lifetime (a route's end, a hidden publication, a link's route going live) is gathered by one request-scoped `HttpCache\ResponseExpiry`, reset between requests; `RouteLiveResolver::isLive()` no longer records anything and `CacheHeadersEventListener::NEXT_PUBLICATION_ATTRIBUTE` is removed ([#745](https://github.com/components-web-app/api-components-bundle/pull/745))
- The CWA profiler panel's recorder (`CwaCollectorData`) and data collector are registered only when the profiler is, so production requests no longer record publishable queries, purges and Mercure updates for it ([#746](https://github.com/components-web-app/api-components-bundle/pull/746))
- The orphan reports are stored through `Repository\Report\OrphanedResourceReportRepository` and `OrphanedFileReportRepository`, their records' Doctrine repositories (replacing `Helper\OrphanedResource\OrphanedResourceReportStore` and `Helper\OrphanedFile\OrphanedFileReportStore`; the old service ids remain as aliases), and `FileInfoCacheManager`'s insert is `FileInfoRepository::insertUnlessStored()`; the SQL is unchanged ([#761](https://github.com/components-web-app/api-components-bundle/pull/761))
- Whether a page is publicly readable is decided by one set of pure functions, `Helper\Route\Reachability`, which the voters, the hidden content purge and the assistant's hidden content check all call ([#750](https://github.com/components-web-app/api-components-bundle/pull/750))
- MCP tools and the change history restore share one access-controlled sub-request kernel (`silverback.api_components.helper.access_controlled_sub_request_kernel`), build their sub-requests with `Helper\SubRequest\SubRequests::json()` and clear the entity managers with `Helper\SubRequest\EntityManagers::clear()`, which the 412 response listener uses too ([#759](https://github.com/components-web-app/api-components-bundle/pull/759))
- The upload limits (`uploadable.image_max_pixels`, `image_max_size` and `profiles`) are one required `Helper\Uploadable\UploadLimits` service, replacing `UploadProfiles` and the two scalars passed with defaults to the upload validators and the orphaned file scan; behaviour is unchanged ([#760](https://github.com/components-web-app/api-components-bundle/pull/760))
- `ImagineFilterGenerator::filter()` and `filteredImageUrl()` take the `UploadableField` and apply its imagine cache control for that generation only, so `MediaObjectFactory`, `UploadableFileManager` and `ImagineVariantGenerator` no longer register variant sources themselves ([#764](https://github.com/components-web-app/api-components-bundle/pull/764))
- `UploadableLoader` takes the published validation groups from `PublishableAttributeReader::getPublishedValidationGroups()`, which now answers `{ShortName}:published` for a class that is not publishable, and `UploadableAttributeReader::concreteUploadableClasses()` is the one walk over every concrete uploadable class ([#765](https://github.com/components-web-app/api-components-bundle/pull/765))
- The `cwa_resource` and `ComponentPosition` serialization group names are built by one `Serializer\CwaGroups::for()`, used by the context builders, `CwaResourceLoader` and the change history's `RecordedFields`, which no longer rebuilds them ([#768](https://github.com/components-web-app/api-components-bundle/pull/768))
- An original's width and height are read by streaming it to a temporary file for `getimagesize()` (`Helper\Uploadable\StoredImageSize`, whose local copy the orphaned file scan's `StoredFile` shares), never by reading the whole object into memory, on upload, on read and in `imagine:generate` ([#772](https://github.com/components-web-app/api-components-bundle/pull/772))
- Whether a write comes from an assistant is decided by one `Mcp\AssistantContext::isActive()` (an assistant token, or a call at the MCP endpoint), which `AssistantDeleteGuard`, `ToolGate` and the change history's `AssistantRestoreGuard` use instead of their own checks ([#781](https://github.com/components-web-app/api-components-bundle/pull/781))
- The security area's queries live in their entities' Doctrine repositories: the attempt counter's SQL in `Repository\Security\AttemptCountRepository`, recovery codes in `Repository\TwoFactor\TwoFactorRecoveryCodeRepository`, passkeys in `TwoFactorPasskeyRepository`, provider identities and sign-in states in `Repository\Sso\SsoIdentityRepository` and `SsoAuthorizationRequestRepository`, and the refresh token storage's in `RefreshTokenRepository`, which the storage is given; `AttemptCounter`, `TwoFactorStore`, `TwoFactorMethods`, `FailedCodeLimiter`, `AuthorizationRequests`, `SsoAccounts` and `SsoUserProviders` take them as arguments. The SQL and query counts are unchanged ([#783](https://github.com/components-web-app/api-components-bundle/pull/783))
- `Action\TwoFactor\ManageAction` is split into one invokable per route (`StatusAction`, `SkipSetupAction`, `StartTotpAction`, `ConfirmTotpAction`, `DisableAction`, `RecoveryCodesAction`, `PasskeyCreationOptionsAction`, `RegisterPasskeyAction`, `DeletePasskeyAction`) sharing `Helper\TwoFactor\TwoFactorEnrolment` and the session-issuing `Helper\TwoFactor\TwoFactorSessionResponder`; routes, paths and responses are unchanged ([#784](https://github.com/components-web-app/api-components-bundle/pull/784))
- Each family of MCP tools has its own state processor (`Mcp\State\ReadToolsProcessor`, `ContentToolsProcessor`, `LiveToolsProcessor`, `HistoryToolsProcessor`) around the shared `Mcp\ToolRunner`, replacing `ToolStateProcessor` and `ContentTools`; the `client_address_resolver` check moves from `McpCompilerPass` to its own `ClientAddressResolverCompilerPass` ([#785](https://github.com/components-web-app/api-components-bundle/pull/785))

### Fixed
- The migration `make:rename-component` generates no longer rewrites `allowed_components` and `allowed_component_ui` during `doctrine:migrations:migrate --dry-run` or `--write-sql`: every row write is queued with `addSql()` ([#743](https://github.com/components-web-app/api-components-bundle/pull/743))
- The account change step-up no longer spends a two-factor code during validation: validation only asks for a missing code, and the code is verified and spent by the user write after validation passes, so the result no longer depends on constraint order and a code is accepted once ([#744](https://github.com/components-web-app/api-components-bundle/pull/744))
- Change history entries written in the same microsecond (two pods) are listed, merged, restored and purged in one order, `sequence` then `id`, instead of whatever order the database returned ([#747](https://github.com/components-web-app/api-components-bundle/pull/747))
- A services reset (`kernel.reset`, between requests in a FrankenPHP worker) no longer forwards audit log entries or sends their alert emails: `AuditLogDispatcher::reset()` only clears what is queued, logging a warning with the number and event names of the entries it drops, and entries are dispatched on `kernel.terminate`, `console.terminate` and Messenger's worker events as before ([#758](https://github.com/components-web-app/api-components-bundle/pull/758))
- A redirecting route is no longer given its target's page and page data while it is normalized: `RouteNormalizer` normalizes the target's instead and copies them into the output, so a normalization that throws can no longer leave the route holding the target's page for the rest of the request ([#754](https://github.com/components-web-app/api-components-bundle/pull/754))

### Tooling
- `StoredVariantStorageCallsTest` sets its memory limit above the current usage instead of a fixed `1G`, and the Mercure test for a route given a future end asserts on the whole date written instead of `2999`, which a random UUID could contain ([#756](https://github.com/components-web-app/api-components-bundle/pull/756))

## [2.0.0-alpha.68](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.67...2.0.0-alpha.68) - 2026-12-14

### Added
- `Entity\Utility\LinkTrait` with `LinkInterface`: a component gets a link, `route` (a `Route` IRI) and `rawPath` (a path, `#fragment`, `http(s)://`, `mailto:` or `tel:` URL, at most 2048 characters), and its output carries `url`, the raw path when set, else the route's path, which only a caller granted `read_route` on that route is given; for anyone else the route is left out too, and an anonymous response expires when the route goes live. A route's path, `liveAt` or `liveUntil` change purges and republishes every link to it ([#736](https://github.com/components-web-app/api-components-bundle/pull/736))
- `uploadable.image_max_size` (a size such as `"20M"`, default `null`, accepts `%env()%`) limits every `#[UploadedImage]` that sets no `maxSize`, and `uploadable.profiles` names upload limits (`{max_size?, mime_types?}`) that `#[UploadedFile(profile: 'document')]` applies where the field sets none, on upload and in the orphaned files report; an unknown profile throws `UnknownUploadProfileException` ([#735](https://github.com/components-web-app/api-components-bundle/pull/735))

### Tooling
- The tampered trusted-device and SSO proof cookie tests change a character to one that always differs, instead of writing `AA`, which left about one cookie in 4,000 unchanged ([#737](https://github.com/components-web-app/api-components-bundle/pull/737))

## [2.0.0-alpha.67](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.66...2.0.0-alpha.67) - 2026-12-14

### Added
- `two_factor.enforce_setup_deadline` (default `false`, accepts `%env(bool:…)%`): when on, skipping two-factor set-up keeps the date of the first skip while two-factor stays off, and once `setup_skip_days` (or the `twoFactorSetupSkipDays` site setting) from it has passed `POST /2fa/skip` is refused and `canSkipSetup` is false; `GET /2fa` adds `setupSkipDeadlineEnforced` ([#733](https://github.com/components-web-app/api-components-bundle/pull/733))

### Fixed
- An attempt limit (two-factor codes, sign-in throttling, password and SSO limits) no longer refuses an attempt under the limit when another request creates the key's counter at the same moment: an attempt whose update found no row and then read one the other request had just inserted was refused without being counted ([#734](https://github.com/components-web-app/api-components-bundle/pull/734))

### Tooling
- CI uses `actions/checkout` 7, `actions/cache` 6, `actions/upload-artifact` 7 and `codecov/codecov-action` 7 ([#724](https://github.com/components-web-app/api-components-bundle/pull/724), [#725](https://github.com/components-web-app/api-components-bundle/pull/725), [#726](https://github.com/components-web-app/api-components-bundle/pull/726), [#727](https://github.com/components-web-app/api-components-bundle/pull/727))

## [2.0.0-alpha.66](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.65...2.0.0-alpha.66) - 2026-12-14

### Breaking
- `RefreshTokenStorageInterface::extend()` takes a third argument, `?\DateTimeImmutable $notAfter = null`, the latest expiry the refresh may give the session, and `findLive()` should return the session's start as `LiveSession::$startedAt`; a custom storage must add both, or its sessions get no maximum age ([#728](https://github.com/components-web-app/api-components-bundle/pull/728))

### Added
- A session ends `user.session_max_age_days` after its sign-in however active it is, 7 days by default (1 to 365, or null for none): its JWT is refused on every request and on refresh as a private problem+json 401 with `reason: "session_expired"`, recorded as a `session_refresh` failure, and a refresh never extends it past that ([#728](https://github.com/components-web-app/api-components-bundle/pull/728))
- `sessionEndsAt` on the user's own record and `/me`: when the current session reaches `user.session_max_age_days` (RFC 3339, UTC), or `null` with no maximum age or no session; never on another user's record, a collection or a Mercure update ([#730](https://github.com/components-web-app/api-components-bundle/pull/730))
- The security audit log records refused access as `access_denied` (outcome `failure`): a 403 to a signed-in user (reason the response's own `reason`, else `forbidden`; target the resource when known), and a 401 for credentials that were presented and refused (`invalid_token`, or `session_revoked` for a JWT of an ended session), never a request with no credentials, an expired JWT, a wrong password, an idle, expired or already recorded session end, or the refusals the module expects (two-factor enrolment, SSO reauthentication, publish permission); each is recorded once per user or network, reason and target in 5 minutes ([#729](https://github.com/components-web-app/api-components-bundle/pull/729))

### Fixed
- A Mercure delete of a draft names the plain IRI in its `@id`, on the public and the private delete, never the IRI with `?draft=1` ([#732](https://github.com/components-web-app/api-components-bundle/pull/732))
- Creating a page or page data whose route is a draft no longer publishes a public Mercure delete of it ([#732](https://github.com/components-web-app/api-components-bundle/pull/732))
- A resource created and updated in one flush is published on Mercure once ([#732](https://github.com/components-web-app/api-components-bundle/pull/732))
- A route path change (`cascadeChildPaths`, or moving a page or page data) republishes on Mercure and purges every page and page data whose route changed, once, with its new `route` IRI ([#732](https://github.com/components-web-app/api-components-bundle/pull/732))
- A change history restore's Mercure updates carry `_metadata.lastWrite` when the restore request sends `X-CWA-Client-Id` ([#732](https://github.com/components-web-app/api-components-bundle/pull/732))

### Tooling
- Dependabot checks the Composer dependencies and GitHub Actions weekly, and `SECURITY.md` states the time frames for fixing a vulnerability by severity ([#723](https://github.com/components-web-app/api-components-bundle/pull/723))

## [2.0.0-alpha.65](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.64...2.0.0-alpha.65) - 2026-12-12

### Changed
- Rich text keeps `lang` and `dir` on every allowed tag, as the module does: `lang` only when it is a language tag (letters, then dash-separated parts of letters and digits, each 1 to 8 long) and `dir` only when it is `ltr`, `rtl` or `auto` in any case; any other value drops only that attribute ([#722](https://github.com/components-web-app/api-components-bundle/pull/722))

## [2.0.0-alpha.64](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.63...2.0.0-alpha.64) - 2026-12-12

### Changed
- Upgrade note: the recommended two-factor settings are the defaults: `two_factor.enforce_required_roles: true` (in the template, `TWO_FACTOR_ENFORCED=true` in `api/.env` / `.env.prod`, and `CWA_API_TWO_FACTOR_ENFORCED` on Kubernetes), `two_factor.required_roles` left at its default (editors, CMS admins, user admins, admins and super admins) and `two_factor.setup_skip_days: 30`. Those users are then asked to set up two-factor at sign-in and may skip it, being asked again every 30 days, an interval user admins can change per site with the `twoFactorSetupSkipDays` site setting; everyone else can set it up from their profile. A site that sets `enforce_required_roles: false` asks nobody ([#718](https://github.com/components-web-app/api-components-bundle/pull/718))
- Rich text keeps `title` on every allowed tag, `type` on `ol` (`1`, `a`, `A`, `i` or `I`), `colgroup` and `col` with a numeric `span`, and, on API writes (not tools), an `<img>` whose `src` is a base64 PNG, JPEG, GIF, WebP or AVIF data URI; an `<img>` whose `src` is not allowed loses only its `src`; and, as the module's sanitiser does, a link's `target` other than `_blank`, `_self`, `_parent` or `_top` is dropped, an `opener` link type is kept, and `target="_blank"` gains `rel` `noopener noreferrer` ([#719](https://github.com/components-web-app/api-components-bundle/pull/719))

### Fixed
- The personal data export's `twoFactor.authenticatorApp` is true only for a confirmed authenticator app, as sign-in decides it, not for a set-up that was started and never confirmed ([#718](https://github.com/components-web-app/api-components-bundle/pull/718))

### Tooling
- Tests for the access token refresh and its sessions, including forged expired tokens (GHSA-f4f4-5h2c-4g45, fixed in 2.0.0-alpha.50), now that the advisory is published ([#720](https://github.com/components-web-app/api-components-bundle/pull/720))
- Composer no longer ignores GHSA-7mxx-3cgm-xxv3 and GHSA-vr2x-7687-h6qv, whose API Platform advisory ranges now resolve (api-platform/core#8980) ([#718](https://github.com/components-web-app/api-components-bundle/pull/718))

## [2.0.0-alpha.63](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.62...2.0.0-alpha.63) - 2026-12-11

### Added
- Site setting `idleTimeoutRoles`, written by user admins, replaces `user.idle_timeout.roles` for who the admins' idle timeout applies to: a comma-separated list of `ROLE_USER`, `ROLE_CMS_EDITOR`, `ROLE_CMS_ADMIN`, `ROLE_USER_ADMIN`, `ROLE_ADMIN` and `ROLE_SUPER_ADMIN`, matched by reached roles; any other value is a 422 on `value`, and unset leaves the configured roles ([#716](https://github.com/components-web-app/api-components-bundle/pull/716))

### Changed
- The `twoFactorSetupSkipDays` site setting is written by user admins (`ROLE_USER_ADMIN`) rather than super admins only ([#716](https://github.com/components-web-app/api-components-bundle/pull/716))

### Fixed
- A username or email address equal to another user's username or email address ignoring case or surrounding whitespace (`Bob` beside `bob`) is refused as a 422 on its field, on create and update, so no two users can share a sign-in identifier ([#715](https://github.com/components-web-app/api-components-bundle/pull/715))

## [2.0.0-alpha.62](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.61...2.0.0-alpha.62) - 2026-12-11

### Breaking
- Column `two_factor_setup_skipped_at` on the user table: generate and run a migration (`doctrine:migrations:diff`) ([#714](https://github.com/components-web-app/api-components-bundle/pull/714))

### Added
- A user required to set up two-factor sign-in may skip it for a while: `POST /2fa/skip` with the enrolment cookie issues a session without the second factor (204, `403 setup_skip_not_allowed` otherwise) and records `two_factor_setup_skipped`; the skip lasts `two_factor.setup_skip_days` (default 30, 0 for none, null for no end), replaced by the super-admin-only site setting `twoFactorSetupSkipDays` (`"0"`–`"365"` or `"never"`); while it lasts the password alone signs in, and `GET /2fa` reports `setupSkipDays`, `setupSkip` (`null` or `{until}`) and `canSkipSetup`; turning two-factor on or a reset ends it ([#714](https://github.com/components-web-app/api-components-bundle/pull/714))
- Two-factor set-up offers a passkey as well as an authenticator app, both when it is required at sign-in and from the account: `GET /2fa` lists `enrolMethods` (`totp`, `passkey`), the first passkey (`POST /2fa/passkeys/options` with the password, then `POST /2fa/passkeys`) turns two-factor on and returns `{recoveryCodes}` as `/2fa/totp/confirm` does, an authenticator app can be added beside a passkey later (`/2fa/totp/confirm` then answers 204), and the only passkey cannot be removed while no authenticator app is set up (409 `last_factor`) ([#714](https://github.com/components-web-app/api-components-bundle/pull/714))

### Changed
- Passkeys are on by default: `two_factor.passkeys.rp_id` defaults to the host of `user.email_links.default_origin` and `allowed_origins` to that origin; a site with neither configured nor a default origin keeps passkeys off ([#714](https://github.com/components-web-app/api-components-bundle/pull/714))

## [2.0.0-alpha.61](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.60...2.0.0-alpha.61) - 2026-12-11

### Breaking
- Unique indexes `user_username` and `user_email_address` on the user table's `username` and `email_address`: generate and run a migration (`doctrine:migrations:diff`), which fails while the table holds an exact duplicate; find them first with `SELECT username, COUNT(*) FROM <user table> GROUP BY username HAVING COUNT(*) > 1` (and the same for `email_address`) ([#713](https://github.com/components-web-app/api-components-bundle/pull/713))

## [2.0.0-alpha.60](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.59...2.0.0-alpha.60) - 2026-12-10

### Changed
- Rich text keeps an `id` on `h1`–`h6` when it matches `^[A-Za-z][A-Za-z0-9_-]{0,63}$`, as the module's allow-list does; any other `id` is dropped ([#712](https://github.com/components-web-app/api-components-bundle/pull/712))

### Tooling
- CI splits the PostgreSQL functional job across three runners and the Symfony 8.1 PHPUnit leg across two ([#711](https://github.com/components-web-app/api-components-bundle/pull/711))
- CI runs the multi-database job on one runner per database (PostgreSQL, MySQL, MariaDB) instead of all three in sequence ([#710](https://github.com/components-web-app/api-components-bundle/pull/710))
- The README no longer calls the bundle a work in progress ([#710](https://github.com/components-web-app/api-components-bundle/pull/710))

## [2.0.0-alpha.59](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.58...2.0.0-alpha.59) - 2026-12-10

### Breaking
- Any write by a signed-in admin carrying `X-CWA-Client-Id` that removes a resource (a `DELETE`, or a publish that deletes the draft) also publishes the writer echo privately on `<iri>?draft=1`, after the public delete: `{"@id", "_metadata": {"deleted": true, "lastWrite": {clientId, userId, at}}}`; the public delete is still the bare `{"@id"}`. Needs `@cwa/nuxt` 2.0.0-alpha.49 or later. ([#706](https://github.com/components-web-app/api-components-bundle/pull/706))
- A relation in a request body that does not resolve (a missing item, an IRI that matches no resource, or an item of another class) is a 422 with one violation at its field, code `UnresolvableRelationException::CODE` (`5c2e9a7d-3f1b-4e86-a0d4-8b7c6e1f2a93`) and message `The item "<IRI>" does not exist.`, on every API Platform version; it was a 400 `Item not found for …`/`Invalid IRI …` error, or a 422 error with no violations for an item of another class. Needs `@cwa/nuxt` 2.0.0-alpha.49 or later. ([#707](https://github.com/components-web-app/api-components-bundle/pull/707))

### Changed
- `api-platform/core` is required at `^4.4.11 || ^5.0.11` (was `^4.4.5 || ^5.0.7`), the first releases with none of API Platform's published security advisories ([#705](https://github.com/components-web-app/api-components-bundle/pull/705))
- Real-time events (`POST /_/realtime`) carry an `expiresAt` 180 seconds after `sentAt` instead of 45, because browsers throttle a background tab's heartbeat to about once a minute ([#706](https://github.com/components-web-app/api-components-bundle/pull/706))

### Fixed
- `make:page-data` prints the page data file for the Nuxt app, `app/cwa/page-data/<Class>/<Class>.ts` with `export default defineCwaPageData({ name, properties: { <property>: { label } } })`, instead of a `cwa.pageData` `nuxt.config.ts` snippet the module no longer reads, and suggests `doctrine:migrations:diff` instead of `make:migration`, as `make:api-component` now does too ([#708](https://github.com/components-web-app/api-components-bundle/pull/708))
- With MCP enabled, the `cwa` MCP server allows the host of `mcp.api_origin` in its DNS rebinding protection, so a site no longer has to set `mcp.servers.cwa.http.allowed_hosts` for its own host; hosts an application sets there are added to it, and `false` still switches the protection off ([#709](https://github.com/components-web-app/api-components-bundle/pull/709))

### Removed
- `silverback:api-components:delete-orphaned-files`, added in 2.0.0-alpha.58: it was for a demo reload job that no longer exists, and orphaned files are deleted from the admin API ([#704](https://github.com/components-web-app/api-components-bundle/pull/704))

## [2.0.0-alpha.58](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.57...2.0.0-alpha.58) - 2026-12-10

### Added
- `silverback:api-components:delete-orphaned-files` deletes orphaned stored files from the console, as `POST /_/orphaned_files/delete` does: the named paths, or every orphaned file with `--all`; exits 1 when a file could not be deleted ([#703](https://github.com/components-web-app/api-components-bundle/pull/703))

### Changed
- `make:api-component` and `make:page-data` generate `#[ApiResource(mercure: true)]`, so a generated component or page data publishes live updates ([#702](https://github.com/components-web-app/api-components-bundle/pull/702))
- A failed HTTP cache flush at the end of a fixture load is logged at warning rather than error, since a load in a Job with no cache server is not a fault; it still never fails the load ([#702](https://github.com/components-web-app/api-components-bundle/pull/702))
- Since 2.0.0-alpha.54 two-factor is required for admin roles, so a project whose test suite signs an admin in with a password alone sets `two_factor.enforce_required_roles` to false in its test environment, for example `%env(bool:TWO_FACTOR_ENFORCED)%` with `TWO_FACTOR_ENFORCED=false` in `.env.test` ([#702](https://github.com/components-web-app/api-components-bundle/pull/702))

### Fixed
- `symfony/html-sanitizer` is a runtime requirement: every component and page data write cleans its strings with it since 2.0.0-alpha.54, so an application without it failed on its first write ([#701](https://github.com/components-web-app/api-components-bundle/pull/701))

### Tooling
- CI splits the coverage and PostgreSQL functional jobs across two runners each and runs Infection on a pull request's changed lines as its own job beside them ([#700](https://github.com/components-web-app/api-components-bundle/pull/700))

## [2.0.0-alpha.57](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.56...2.0.0-alpha.57) - 2026-12-10

### Breaking
- Every normalized `Collection` component, subclasses included, carries `_metadata.collection.queryParameters`: the sorted query parameter names its listed resource applies (its filters and `QueryParameter`s as Hydra's `search` template writes them, plus the pagination parameters the client may set), `[]` when the resource IRI resolves to no collection or an assistant's listing of it is refused; `_metadata.collection` was `true` ([#698](https://github.com/components-web-app/api-components-bundle/issues/698))

### Tooling
- CI runs the coverage leg across processes like every other test leg, and cancels a branch's or pull request's older run when a newer one starts ([#696](https://github.com/components-web-app/api-components-bundle/pull/696))

## [2.0.0-alpha.56](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.55...2.0.0-alpha.56) - 2026-12-10

### Added
- A change history restore of a resource with upload fields says that earlier files are not kept and cannot be restored: the preview, the restore's response and the `restore_version` tool's result carry `files: {restorable: false, reason: "not_kept", fields: [...]}`, and every other field is restored as before ([#697](https://github.com/components-web-app/api-components-bundle/pull/697))

### Fixed
- With `mercure.secure_subscriptions` on, a resource's topic is no longer granted to a user its operation `security` refuses whatever the object, nor when that expression throws; a rule that depends on the object leaves the topic to the resource's own grant, and a Mercure grant expression is granted whenever no object could refuse it ([#693](https://github.com/components-web-app/api-components-bundle/issues/693))
- A `publishedAt` that is not a date (`"banana"`, a list, a number) on a `PATCH` or `PUT` of an existing publishable resource was a 500; it is now refused exactly as API Platform refuses any invalid date (a 422 on API Platform 5), and a drafts-only editor still gets the 403 for changing it ([#694](https://github.com/components-web-app/api-components-bundle/issues/694))

## [2.0.0-alpha.55](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.54...2.0.0-alpha.55) - 2026-12-10

### Changed
- Stored uploads and imagine variants carry a content disposition on Google Cloud Storage and S3, `inline` only for PNG, JPEG, GIF, WebP, AVIF and HEIC/HEIF and `attachment` for every other type, so a file opened from the bucket follows the download endpoint's rule; `silverback:api-components:stored-files:set-metadata` is a one-off that applies it (and the configured `Cache-Control`) to files stored before this release, and will be removed in the next release ([#691](https://github.com/components-web-app/api-components-bundle/pull/691))

### Tooling
- Composer ignores advisories GHSA-7mxx-3cgm-xxv3 and GHSA-vr2x-7687-h6qv, whose ranges in API Platform's repository advisories cover every version and blocked every install; removed when [api-platform/core#8980](https://github.com/api-platform/core/issues/8980) is fixed ([#691](https://github.com/components-web-app/api-components-bundle/pull/691))

## [2.0.0-alpha.54](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.53...2.0.0-alpha.54) - 2026-12-10

### Breaking
- A new or changed password needs at least 15 characters by default (was 12; `user.password_policy.min_length`, still 8 to 4096), the NIST SP 800-63B-4 minimum when a password is the only factor; `GET /_/password_policy` reports `minLength: 15`, and existing passwords still sign in, since only a password being set is checked ([#686](https://github.com/components-web-app/api-components-bundle/pull/686))
- Two-factor sign-in is required by default of every admin-type account: `two_factor.required_roles` defaults to `[ROLE_CMS_EDITOR, ROLE_USER_ADMIN]`, so editors, CMS admins, user admins, admins and super admins. An admin without it is asked to set it up on their next request (403 `two_factor_enrolment_required`) without being signed out, and enrols with the session they already have; a provider (SSO) sign-in lands on enrolment too. `required_roles: []` turns it off ([#686](https://github.com/components-web-app/api-components-bundle/pull/686))
- Require the current password to change your own password: a signed-in user writing their own `plainPassword` through `PATCH` or `PUT` must send `oldPassword` (a 422 on `oldPassword` otherwise), with or without two-factor sign-in; an SSO-only user's recent provider sign-in stands in for it. A user admin setting another user's password, and a password reset, are unchanged ([#688](https://github.com/components-web-app/api-components-bundle/pull/688))

### Added
- `two_factor.enforce_required_roles` (default `true`, accepts `%env(bool:…)%`): false requires two-factor of nobody whatever `required_roles` says, so one image can serve a demo site ([#686](https://github.com/components-web-app/api-components-bundle/pull/686))

### Changed
- Serve uploaded files as attachments with a sandbox policy: the download endpoint shows only PNG, JPEG, GIF, WebP, AVIF and HEIC/HEIF inline, serves every other file (SVG, PDF, HTML included) as an attachment, and sends `Content-Security-Policy: sandbox; frame-ancestors 'none'` and `X-Content-Type-Options: nosniff` on every file; an `<img>` still shows an SVG, opening its URL downloads it ([#687](https://github.com/components-web-app/api-components-bundle/pull/687))
- Every string written to a component or page data through the API is cleaned with the same HTML allow-list as an assistant's input: markup outside it is removed, text with no tag is stored as sent, and a value starting with `javascript:`, `vbscript:` or `data:`, or holding a null character, is a 422 on its field; an upload field and an association are left alone, and an image may come from any web host (the assistant's host list still applies to the assistant) ([#689](https://github.com/components-web-app/api-components-bundle/pull/689))

## [2.0.0-alpha.53](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.52...2.0.0-alpha.53) - 2026-12-10

### Breaking
- Sessions started before 2.0.0-alpha.50 carry no session id, so on upgrade their JWT and refresh token are refused (`session_revoked`) and those users sign in again; sessions started on 2.0.0-alpha.50 or later are kept ([#668](https://github.com/components-web-app/api-components-bundle/pull/668))
- `RefreshTokenStorageInterface` gains `findLive(user, sessionId)` and `recordActivity(user, sessionId, at)`, and `expireAll()` an optional session to keep; a JWT is refused as soon as its session ends (sign-out, sign-out everywhere, a disabled account, a password change), not when it expires, and a JWT with no session is refused ([#663](https://github.com/components-web-app/api-components-bundle/issues/663))
- A session ends once it has been idle longer than its limit, 30 minutes for a CMS or user admin (`user.idle_timeout.default_minutes`, 5 to 1440 or null, and `.roles`), measured from its last request on every request and refresh; changing your own password now keeps the session that changed it ([#663](https://github.com/components-web-app/api-components-bundle/issues/663))
- The refresh token table needs a nullable `last_activity_at` column (UTC), set at sign-in and on a request at most once a minute; a request with `X-CWA-Background: 1`, and `POST /_/realtime`, is not activity ([#668](https://github.com/components-web-app/api-components-bundle/pull/668))
- The Mercure subscriber cookie and its token now expire with the JWT (`lexik_jwt_authentication.token_ttl`), not `refresh_token.ttl`, and are reissued on each refresh ([#668](https://github.com/components-web-app/api-components-bundle/pull/668))
- A role change that changes the idle default applying to a user clears their own `idleTimeoutMinutes`, unless the same write sets it ([#668](https://github.com/components-web-app/api-components-bundle/pull/668))
- An environment value for `user.idle_timeout.default_minutes` outside 5 to 1440 (`0`, `abc`) is refused when the service is built ([#668](https://github.com/components-web-app/api-components-bundle/pull/668))
- A JWT refused because its session ended is a `private, no-store` problem+json 401 with `reason` `idle_timeout` or `session_revoked`, on every path and on refresh, and a refused refresh is now `JWT_INVALID`, not `JWT_EXPIRED` ([#668](https://github.com/components-web-app/api-components-bundle/pull/668))
- A new or changed password needs at least 12 characters (`user.password_policy.min_length`, 8 to 4096) and must not be in a known data breach (`user.password_policy.not_compromised`, on by default; only the first five characters of its SHA-1 hash are sent to Have I Been Pwned, and an unreachable service lets it through with a warning), on the API and the user forms; `user:create` warns about a password outside it and still creates the user, and `UserFactory` (fixtures) does not apply it; existing passwords still sign in. The breach check gives up after 2 seconds idle or 3 in all, and is skipped on a form's validate-only `PATCH`. A form view's `vars` now carry `errorCodes` beside `errors`: each error's violation code in the same order, or `null`, so a client can recognise a breached password on a Symfony form. The short-password message is now "Use at least 12 characters.", and `symfony/http-client` is required ([#660](https://github.com/components-web-app/api-components-bundle/issues/660))
- The change history is on by default; run the migration, or set `change_history.enabled: false` ([#333](https://github.com/components-web-app/api-components-bundle/issues/333))
- `RouteRepository::findNextLiveAt()` is replaced by `findNextScheduledChange()`, the next `liveAt` or `liveUntil` after a moment; the `route` table has a new nullable `live_until` column, so generate and run a migration ([#656](https://github.com/components-web-app/api-components-bundle/issues/656))
- A sign-in at `/login` can now answer `200 {"twoFactor": {"methods": [...]}}` with only a five-minute challenge cookie, instead of `204` with the session cookies, for a user who has two-factor sign-in on; the session comes from `POST /2fa/verify`. A user in `two_factor.required_roles` who has not set it up gets a `403` with `reason: two_factor_enrolment_required` and an enrolment cookie. The `/2fa/` paths must be public for `POST` in `access_control`, and the user table needs four columns and two new tables (a migration) ([#657](https://github.com/components-web-app/api-components-bundle/issues/657))
- `PublishableStatusChecker`'s `$permission` argument is now `$draftPermission` beside an optional `$publishPermission`, and `isGranted()` means "may read and edit drafts" (`isPublishGranted()` is new); `ContentWriteSecurityResourceMetadataCollectionFactory` takes `$draftPermission` and `$publishPermission`; `PublishableNormalizer` takes a `DraftWriteGuard`. `ROLE_CMS_ADMIN` now reaches `ROLE_CMS_EDITOR`, the default `user.idle_timeout.roles` lists it, and a `ComponentPosition` read by an account that may edit drafts carries the `ComponentPosition:read:draft` group (`pageDataProperty`, `pageDataClass`). `MercureAuthorization` takes a `$realtimeSecurity` argument. Collaboration state, the real-time channel (its Mercure grant too) and `GET {component}/usage` need the draft permission rather than `ROLE_CMS_ADMIN`, and `routable_security`, when a site does not set it, is the draft read expression rather than `is_granted('ROLE_CMS_ADMIN')`, so an editor reads pages no live route reaches (an explicit value, `null` included, is kept) [#680](https://github.com/components-web-app/api-components-bundle/issues/680)
- `ext-sodium` is required, to encrypt two-factor secrets at rest ([#657](https://github.com/components-web-app/api-components-bundle/issues/657))
- A two-factor trusted-browser cookie's path is now the parent of the login route (`/` or `/_api/`), not the login route itself, so a provider sign-in's callback reads it too; browsers keep an old cookie at `/login` until it expires ([#658](https://github.com/components-web-app/api-components-bundle/issues/658))

### Added
- Separate permissions for editing drafts and publishing: `publishable.draft_permission` (default `is_granted('ROLE_CMS_EDITOR')`, and the publish permission always grants it too) and `publishable.publish_permission` (default `publishable.permission`), `#[Publishable(draftGranted:)]` beside `isGranted` (which keeps meaning publish), and a `ROLE_CMS_EDITOR` role under `ROLE_CMS_ADMIN`. An account that may edit drafts but not publish creates, edits, reads and deletes drafts of publishable components, adds a new draft to a group and creates an empty group; anything visitors would see at once is a 403 with a `detail` saying why and a `reason` (`publish_permission_live_change`, `_publish`, `_published_version`, `_delete`, `_new_draft_only`, `_empty_group`) (a publication date, `?published=true`, deleting published content, moving, reordering or removing positions, `/move`, and writes to pages, layouts, routes, page data, groups and components that are not publishable). `/me` carries `canPublish`, a change history restore by such an account goes into the draft, collaboration state, the real-time channel and component usage work for it, and the assistant's live changes and site settings need the publish permission [#680](https://github.com/components-web-app/api-components-bundle/issues/680)
- `POST /me/delete` lets a user delete their own account (on by default; `user.self_delete.enabled: false` turns it off), confirmed with their password (or a recent SSO sign-in) and second factor, refused for the last super admin, signing them out everywhere and clearing their cookies. Deleting any user pseudonymises the audit entries about them (a stable keyed `deleted-user-…` name, addresses, user agents and fingerprints cleared) and names them by the same pseudonym in their change history, keeping the edits. `/me` carries `canDeleteSelf`. `POST /users/{id}/forget` (a user admin who can manage the user, with their own step-up) and `silverback:api-components:user:forget <id|username|email>` delete the user if they still exist, then also scrub every audit label, failed sign-in fingerprint and change history snapshot value naming them, for an already-deleted user too, recorded as `user_forgotten` without naming them. `PersonalDataInventory` gives each column's erasure behaviour ([#671](https://github.com/components-web-app/api-components-bundle/issues/671))
- `silverback:api-components:audit-log:pseudonym <user id>` prints the `deleted-user-…` label a deleted user's audit and change history entries carry, and with `--entries` how many entries carry it, for an investigation; it changes nothing. The personal data inventory says audit entries are kept pseudonymised until `audit_log.max_age_days` for security and legal claims (GDPR Art. 17(3)(e) and Recital 49) ([#671](https://github.com/components-web-app/api-components-bundle/issues/671))
- `POST /me/export` and, for a user admin who can manage the user, `POST /users/{id}/export`, confirmed with the caller's password (or a recent SSO sign-in) and second factor: a JSON attachment (`private, no-store`) of everything the bundle stores about a user (profile, `adminPreferences` in their own export only, sessions, two-factor and passkey metadata, linked providers, assistant connections and allowed hosts, audit entries about them with anyone else's identity, address and agent removed, and change history they made, up to 10000 each with `truncated` saying which were cut) and never a secret, hash, token, proof, state or verifier; each export is recorded as `personal_data_exported`. `Privacy\PersonalDataInventory` lists every personal-data column with its purpose, retention and where the export holds it ([#662](https://github.com/components-web-app/api-components-bundle/issues/662))
- `POST /me/sign_out_everywhere` and, for a user admin who can manage the user, `POST /users/{id}/sign_out_everywhere` (204) end every session (provider sign-ins included), two-factor and SSO proof and assistant connection, recorded as `sign_out_everywhere`; a user's `idleTimeoutMinutes` (self or user admin, a self-chosen value no longer than the default) and `effectiveIdleTimeoutMinutes`; a refused refresh is recorded as `session_refresh` with `idle_timeout` or `session_revoked` ([#663](https://github.com/components-web-app/api-components-bundle/issues/663))
- A user's `defaultIdleTimeoutMinutes`, the idle default that applies to them or null, shown with `effectiveIdleTimeoutMinutes` ([#668](https://github.com/components-web-app/api-components-bundle/pull/668))
- A user's write to their own `idleTimeoutMinutes` can only shorten their limit, user admins included; a user admin sets a longer one only for someone else ([#668](https://github.com/components-web-app/api-components-bundle/pull/668))
- The admins' idle limit is a site setting, `idleTimeoutMinutes` (whole minutes from 5 to 1440, or `off`), written only by a user admin, replacing `user.idle_timeout.default_minutes` while set (a `DELETE` or a `null` value unsets it) ([#668](https://github.com/components-web-app/api-components-bundle/pull/668))
- Password sign-ins are throttled in the database, on every firewall: after 5 wrong passwords for one user (every name that loads them counts together) from one network (a /64 for IPv6) or 50 from one network in 15 minutes (`user.login_throttling.user_limit`, `.network_limit`), a sign-in is a private problem+json `429` with `reason: too_many_attempts` and `Retry-After`, the same for an unknown username; a right password does not count (`user.login_throttling.enabled`). Symfony's own `login_throttling` gets the same `429`. Password reset and verification resend requests are also limited to 10 per network in 15 minutes (`user.email_request_limit.network_limit`), and a request refused by its own user's throttle gives its count back. A sign-in for an unknown username verifies a dummy hash, so it takes as long as a wrong password. `GET /_/password_policy` tells a form the rules (`minLength`, `maxLength`, `notCompromised`) ([#660](https://github.com/components-web-app/api-components-bundle/issues/660))
- A security audit log at `GET /_/audit_log_entries` for user admins (`private, no-store`, 50 a page, filtered by `actor`, `event`, `target`, `outcome` and `createdAt[after]`/`createdAt[before]`, a bad filter a problem+json 400 naming its `parameter`): sign-ins and their failures (each wrong two-factor code at sign-in included, and a wrong step-up code as `step_up`, an unknown username kept only as a keyed fingerprint), sign-outs, password changes and resets, email address and username changes, users created, enabled, disabled, deleted and their roles changed, two-factor turned on, off, reset and locked, assistants connected, their live changes and every disconnection with its `reason` (by the user, a removed host, a password change, a disabled account, a two-factor change or reset, a refused refresh or a reused token), and site settings, each with who, its `source` (`console`, `anonymous`, `user` or `assistant`), any assistant, the target and its name at the time (`target.label`), the client address, the browser and a UTC time, and never a password, token or code. Entries are kept for `audit_log.max_age_days` (365) and their client addresses for `audit_log.client_address_max_age_days` (90), purged by `silverback:api-components:purge-audit-log`; a failed write is logged and never fails the request. Needs a migration for its table ([#661](https://github.com/components-web-app/api-components-bundle/issues/661))
- Every stored audit log entry is forwarded, after the response and only once committed, as one record on the Monolog channel `cwa_audit` with the entry's JSON fields as its context (`info`, or `warning` for a failure), for a site to route to syslog, JSON lines or a log exporter; and user admins (or `audit_log.alerts.recipients`) are emailed, at most once per rule and subject in each window, about `failed_sign_ins` (10 for one account or one network in 15 minutes), `admin_role_granted` and `two_factor_reset`, each with `enabled` and its thresholds under `audit_log.alerts`, linking to `audit_log.alerts.admin_page_path` (`/_cwa/settings#security`) ([#672](https://github.com/components-web-app/api-components-bundle/issues/672))
- `switch_user` is audited: `impersonation_started` (once per admin, account and session, as a stateless firewall switches on every request) and `impersonation_ended` name the real user as the actor and the account as the target, every entry recorded while acting as someone names them in `impersonatedBy: {"@id", label}`, and user admins are emailed when someone starts acting as an account (`audit_log.alerts.impersonation_started`). Deleting or forgetting a user pseudonymises them where they acted as someone and clears that id, and their export lists those entries. Needs a migration for two nullable columns on the audit log table ([#672](https://github.com/components-web-app/api-components-bundle/issues/672))
- Two-factor sign-in with an authenticator app (TOTP), recovery codes and passkeys (`two_factor.passkeys.rp_id` and `allowed_origins`), set up and managed under `/2fa`, with trusted browsers (`two_factor.trusted_device`, 30 days), roles that must use it (`two_factor.required_roles`, none by default), a second factor asked for when turning on an assistant's live changes or changing an email address, a user admin's reset at `POST /2fa/reset/{id}` and `silverback:api-components:user:reset-two-factor` for a locked-out super admin; wrong codes are limited to 30 a minute per network, 5 per user in 15 minutes and 20 per user in a day (each per fixed window, not sliding), after which every factor is refused until the day ends or a reset and the user is emailed (`emails.two_factor_blocked`), each a 429 problem+json with a `reason` ([#657](https://github.com/components-web-app/api-components-bundle/issues/657))
- Experimental MCP tools, off by default (`silverback_api_components.mcp.enabled`), that let a CMS admin's assistant read the site, create hidden pages and edit component drafts with that admin's permissions; an image in HTML they write is kept only when it is relative or on the site's own hosts or `mcp.image_hosts` ([#333](https://github.com/components-web-app/api-components-bundle/issues/333))
- Optional OAuth sign-in for the MCP tools (`mcp.sign_in`), off by default: each CMS admin approves and disconnects their own assistants, and only `claude.ai`, `claude.com`, `chatgpt.com` and loopback callbacks are allowed until an admin adds a host. It needs `league/oauth2-server`, a firewall, a root route import and a migration for four tables ([#333](https://github.com/components-web-app/api-components-bundle/issues/333))
- `client_address_resolver` names the service (`ClientAddressResolverInterface`) whose address the assistant sign-in and two-factor limits count by, for a site behind a CDN; the default is the client IP Symfony trusts ([#333](https://github.com/components-web-app/api-components-bundle/issues/333))
- With `mcp.sign_in.live_changes` on (off by default), an admin who can publish can let one assistant publish, schedule, make pages live and change live pages, after entering their password (only wrong passwords count toward the limit of five in 15 minutes); assistants never delete anything. A bad CSRF token and an admin who cannot publish are told apart by a `reason` in the 403, and `PATCH /_/assistant_connections/{id}` also takes `application/merge-patch+json`. Needs a `live_changes` column on the connections table ([#333](https://github.com/components-web-app/api-components-bundle/issues/333))
- A site-wide change history (`change_history.enabled`), readable as version history by whoever may edit drafts at `/_/change_history_entries` (searchable with `q` and `createdAt[after]`/`createdAt[before]`), with a preview and a restore of the version after any change at `/_/change_history_entries/{id}/restore` and through the `list_changes` and `restore_version` MCP tools, purged by `silverback:api-components:purge-change-history`; each reader sees only entries of classes whose drafts they may edit, and a tool sees only whether a change was its caller's. Needs a migration for its table ([#333](https://github.com/components-web-app/api-components-bundle/issues/333))
- `Route.liveUntil` (admin-only) ends a route's publication: from that time the route and everything below it is hidden from the public as a route that is not live yet is, the earliest `liveUntil` among routed ancestors wins (`_metadata.effectiveLiveUntil` for admins), it must be after `liveAt` when both are set, anonymous responses that depend on such a route are cached no later than it with `Expires`, and `PageBuilder`/`PageDataBuilder` and `generate-fixtures` support it ([#656](https://github.com/components-web-app/api-components-bundle/issues/656))
- With live changes, an assistant can end a route's publication or remove its end with the `set_route_live_until` MCP tool; without them no tool, restore or component field writes `liveUntil`. The change history records a `liveUntil` that brings a route back as a `publish` (any other `liveUntil` change, and a `liveAt` on a route that has ended, is an `update`), and restoring a route's `schedule` puts back the `liveUntil` it set ([#656](https://github.com/components-web-app/api-components-bundle/issues/656))
- Default security headers on the API's responses, each only when the response has none: `X-Content-Type-Options: nosniff` on every response, `Content-Security-Policy: frame-ancestors 'none'` and `X-Frame-Options: DENY` on everything but an application's own HTML, and `Referrer-Policy: no-referrer` on the assistant sign-in, SSO start, callback, link and reauthentication, and email link routes ([#670](https://github.com/components-web-app/api-components-bundle/issues/670))
- Sign-in with Google, Microsoft or GitHub for users who already have an account (`sso.google`, `sso.microsoft`, `sso.github`, with `sso.api_origin`), never creating one: an admin links an account while signed in, and a first sign-in links a user who reaches no admin role only when the provider vouches for an email address in the provider's `allowed_domains` that is the user's verified address. Two-factor and trusted browsers apply as for a password, `ssoOnly` (user admins) turns password sign-in off, removing the last way to sign in is refused, and linking or removing an account emails the user (`emails.sso_linked`, `emails.sso_unlinked`). An SSO-only user confirms sensitive changes (two-factor, email, linking, unlinking, assistant live changes) with a fresh sign-in at a linked provider (`POST /sso/{provider}/reauthenticate`, landing on `?sso_reauthenticated=<provider>`) instead of a password, and turning `ssoOnly` on makes the old password unusable. An SSO-only user without that proof is a 403 with `reason: sso_reauthentication_required`; unlinking is `POST /sso/identities/{provider}/unlink`; a link's or reauthentication's errors land on its own redirect; `GET /sso/identities` gives `needsRelink`; `ssoOnly` is on the user's own `/me`, and user admins read `ssoProviders`. An `ssoOnly` user whose every linked account was linked automatically cannot be given an admin role (422 on `roles`), nor such an admin made `ssoOnly` (422 on `ssoOnly`). Audited: a provider sign-in is `sign_in` with `reason: sso_<provider>` (also when completed by a second factor or enrolment), a known account refused there a `sign_in` failure with the landing's error, and linking and unlinking are the new `sso_linked`/`sso_unlinked` events with the provider as `reason`. Microsoft links a first sign-in only with the `xms_edov` optional claim, and reauthentication needs the `auth_time` optional claim; GitHub never links a first sign-in, so `sso.github.allowed_domains` is refused. Needs a migration on every site, with or without a provider on, for two tables (`_acb_sso_identity` has an `auto_linked` column) and a `sso_only` column, so turning a provider on later is configuration only, and `GET /sso/` open to anonymous callers in `access_control` ([#658](https://github.com/components-web-app/api-components-bundle/issues/658))
- Sign-in with any OpenID Connect provider (`sso.oidc.<name>`: `label`, `issuer`, `client_id`, `client_secret`, `scopes`, `claims`, `allowed_domains`, `auto_link`, `trust_email_without_verified_claim`), discovered from `<issuer>/.well-known/openid-configuration` and sharing the presets' flow, linking rules and tables; `/sso/providers` lists each with its label and `preset: oidc`, and a provider whose discovery fails answers `provider_error` (a 502 with `reason: provider_error` for a link or reauthentication start) without affecting the others ([#673](https://github.com/components-web-app/api-components-bundle/issues/673))

### Fixed
- With `switch_user` on, switching to a username that is not an account is a 403, not a 500: a JWT payload without the user's claims is a `UserNotFoundException`, so the next user provider looks ([#672](https://github.com/components-web-app/api-components-bundle/issues/672))
- Two-factor sign-in applies on security-bundle 7.4.0, which skipped the decorated success handler; a session cookie without the second factor is never issued to a user with two-factor on (401, whatever issued it); a user admin cannot reset their own two-factor (403 `use_disable`) and one with two-factor resets with `{password, twoFactorCode}`; a user with two-factor changing their own password or email address gives `oldPassword` and `twoFactorCode`, and a right code beside another violation is not spent; a cross-site two-factor `POST` without a JSON content type is 403 `cross_site`; turning two-factor on or off, or a reset, disconnects every assistant, and an assistant of a user who must still set it up is refused; a code refused by a user's limit no longer counts toward its network's ([#657](https://github.com/components-web-app/api-components-bundle/issues/657))
- An assistant's restore from the change history is held to the assistant rules with sign-in off too, never writes into content scheduled to go public or takes a component out of its place or leaves a layout on no page without the live changes permission, never puts back a listing of anything but site content, and returns the resource and its new entry as a tool reads them ([#333](https://github.com/components-web-app/api-components-bundle/issues/333))
- Change history entries record their row's id, so a route made at an old path neither lists nor restores the old route's history; a restore reads the versions it needs in pages; a label never comes from a field with its own security and is read from a reference not loaded yet, a group or position has no label, a restore is labelled with the name it restores, `canRestore` is false once the item is gone, and every restore 409 names its `reason` (`gone`, `group_gone`, `changed`, `address_reused`) ([#333](https://github.com/components-web-app/api-components-bundle/issues/333))
- Attempts at the live changes password are counted in the database (`_acb_attempt_counter`, a new table in every schema, also used by later limits) before the password is checked, so the limit of five holds across pods and for attempts at the same time ([#333](https://github.com/components-web-app/api-components-bundle/issues/333))

### Tooling
- The audit log's SQL tests run on PostgreSQL 16, MySQL 8.0 and MariaDB 10.11 in the database CI job ([#661](https://github.com/components-web-app/api-components-bundle/issues/661))
- The change history's SQL tests also run on PostgreSQL 16, MySQL 8.0 and MariaDB 10.11 in the database CI job ([#333](https://github.com/components-web-app/api-components-bundle/issues/333))
- The provider sign-in's single-use state and account uniqueness run on PostgreSQL 16, MySQL 8.0 and MariaDB 10.11 in the database CI job ([#658](https://github.com/components-web-app/api-components-bundle/issues/658))
- The two-factor replay guards run on PostgreSQL 16, MySQL 8.0 and MariaDB 10.11 in the database CI job, and every PHP leg installs `sodium` ([#657](https://github.com/components-web-app/api-components-bundle/issues/657))
- The two-factor functional tests freeze the global clock when they generate a TOTP code, so a code one or two steps away is no longer judged a step later when the request crosses a 30-second boundary ([#664](https://github.com/components-web-app/api-components-bundle/pull/664))
- GitGuardian skips `tests/` (`.gitguardian.yaml`), whose fixtures it read as secrets ([9e4362fc](https://github.com/components-web-app/api-components-bundle/commit/9e4362fc))

## [2.0.0-alpha.52](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.51...2.0.0-alpha.52) - 2026-12-08

### Fixed
- The container compiles with API Platform's HTTP cache invalidation switched off, which failed since 2.0.0-alpha.50 ([#654](https://github.com/components-web-app/api-components-bundle/pull/654))

### Tooling
- The full mutation run is nightly on `main`, or started by hand, instead of on every push; a pull request still checks its changed lines ([#653](https://github.com/components-web-app/api-components-bundle/pull/653))

## [2.0.0-alpha.51](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.50...2.0.0-alpha.51) - 2026-12-08

### Breaking
- A new or changed route path cannot contain `%` (a 422 on `path`, like whitespace, `?` and `#`); a stored path stays valid until it is changed ([#644](https://github.com/components-web-app/api-components-bundle/pull/644))
- The API refuses to delete, disable or demote the last enabled super admin, with a 422 "This is the last super admin account." on `enabled` or `roles`, or on the resource for a `DELETE`; console commands and fixtures are exempt ([#646](https://github.com/components-web-app/api-components-bundle/pull/646))
- `UserRepositoryInterface` has two new methods, `findEnabledAccountStates()` and `lockAccountStates()`, for an application with its own user repository ([#646](https://github.com/components-web-app/api-components-bundle/pull/646))
- A changed username cannot be another user's email address, and a changed email address cannot be another user's username (a 422 on the field); stored values stay valid until they are changed ([#648](https://github.com/components-web-app/api-components-bundle/pull/648))
- `UserRepositoryInterface` has two new methods, `isUsernameOfAnotherUser()` and `isEmailAddressOfAnotherUser()`, for an application with its own user repository ([#648](https://github.com/components-web-app/api-components-bundle/pull/648))
- The Mercure subscriber cookie grants the live topic of CWA content by the same rule as every other class, whatever its `mercure` option: to callers granted its drafts, or to those the class names in the `MercureAuthorization::LIVE_TOPIC_SECURITY_EXTRA_PROPERTY` extra property. Public updates need no grant and are unaffected ([#649](https://github.com/components-web-app/api-components-bundle/pull/649))

### Changed
- Siblings in `GET /_/route_children/{id}` and `redirectedFrom` on a route are ordered by path ([#647](https://github.com/components-web-app/api-components-bundle/pull/647))

### Fixed
- A query string that is not valid UTF-8 or holds a NUL byte is a 400 on every database, instead of a 500 on PostgreSQL ([#647](https://github.com/components-web-app/api-components-bundle/pull/647))
- Emptying a to-many association with Doctrine's `clear()` purges the components it held from the HTTP cache ([#647](https://github.com/components-web-app/api-components-bundle/pull/647))
- A page behind `route_security` that routeless page data makes readable as its template is listed in `GET /_/pages` ([#647](https://github.com/components-web-app/api-components-bundle/pull/647))
- A user is looked up by username first, then by email address ([#648](https://github.com/components-web-app/api-components-bundle/pull/648))

## [2.0.0-alpha.50](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.49...2.0.0-alpha.50) - 2026-12-08

### Breaking
- Relations follow API Platform's own rule for nested documents, and an application's `writableLink` is respected: the bundle enables them only for a component's `componentPositions` and a page's or page data's `route`, so any other relation that should accept one needs `#[ApiProperty(writableLink: true)]` ([#627](https://github.com/components-web-app/api-components-bundle/pull/627))
- A nested document can create a CWA resource where the relation accepts one, but never update an existing one, and never creates or updates a user: send the IRI, and write the resource through its own endpoint ([#627](https://github.com/components-web-app/api-components-bundle/pull/627))
- `refresh_token.ttl` must be an integer of at least 1 or an integer environment variable (`%env(int:TTL)%`, which used to become 0); a quoted number is refused ([#628](https://github.com/components-web-app/api-components-bundle/pull/628))
- `mercure.hub_name`, `enabled_components.*` and `refresh_token.handler_id`, `cookie_name` and `database_user_provider` refuse an environment variable by name, because they are fixed when the container is compiled ([#628](https://github.com/components-web-app/api-components-bundle/pull/628))
- A component position's `path` header resolves a route only when the caller may read that route (`read_route`), and page data by IRI only when the caller may read it (`read_routable`); any other path is treated as one that does not exist, and its response is `private, no-store`. A resolved response also carries its route's cache tag ([#629](https://github.com/components-web-app/api-components-bundle/pull/629))
- The internal read behind a public Mercure update is built only from the deployment's own request values (host, scheme, port, base URL, proxy headers), so no header of the writing request reaches it, custom ones included; a dynamic position's public update therefore has no page data component or `_metadata.pageDataPath` ([#629](https://github.com/components-web-app/api-components-bundle/pull/629))
- The private (`?draft=1`) Mercure topic of a resource class that is not CWA content, publishable or `SiteConfigParameter` is granted only when the class names the security expression to check, in the `MercureAuthorization::PRIVATE_UPDATES_SECURITY_EXTRA_PROPERTY` (`mercure_private_updates_security`) extra property of its operation or `#[ApiResource]`; content grants are unchanged ([#630](https://github.com/components-web-app/api-components-bundle/pull/630))
- The bundle no longer requires `nelmio/cors-bundle`, `lcobucci/clock` or `ramsey/collection`, which it never used: an application that uses one must require it itself, and a CWA template project must run `composer require nelmio/cors-bundle` with this update, or Flex removes its CORS configuration ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))
- An application's email keeps its own From; the bundle used to replace it with `MAILER_EMAIL` on every email sent ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))
- `UploadableUrlGeneratorInterface::TAG` is `silverback.api_components.uploadable.url_generator` (it was misspelt `silveback…`); a service tagged with the old string must be updated ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))
- `GET /_/routes/{id}/children` and `GET /_/routes/{id}/redirects` are now `GET /_/route_children/{id}` and `GET /_/route_redirects/{id}`, with the same access and bodies, except that the redirects response's `@id` is the route's own `/_/routes/…` IRI with no `/redirects` suffix ([#635](https://github.com/components-web-app/api-components-bundle/pull/635))
- `/password/reset/request/{username}`, `/resend-verify-email/{username}` and `/resend-verify-new-email/{username}` are `POST` only, with no body, and a `GET` is a 405; an application whose `access_control` requires a login for `POST` must add a `PUBLIC_ACCESS` rule for them before it ([#635](https://github.com/components-web-app/api-components-bundle/pull/635))
- 77 wiring classes (commands, listeners, normalizers, state providers and processors, metadata factories, constraint validators) are `final` and 29 more are `@internal`: decorate the service instead of extending or mocking its class. `ComponentGroup` is no longer `@internal` ([#638](https://github.com/components-web-app/api-components-bundle/pull/638))
- The Mercure subscriber cookie grants a class's live topic only to callers granted its drafts, or to those the class names in the `MercureAuthorization::LIVE_TOPIC_SECURITY_EXTRA_PROPERTY` extra property; CWA content whose `mercure` option is `private` or an expression keeps it for every signed-in user. Public updates need no grant and are unaffected. `_metadata.mercureSubscribeTopics` on the user lists the same grants, so it is empty for most users and is not a list of topics to subscribe to ([#639](https://github.com/components-web-app/api-components-bundle/pull/639))
- A Mercure update of an unpublished resource that the bundle makes private is published on the `?draft=1` topic ([#639](https://github.com/components-web-app/api-components-bundle/pull/639))
- API Platform's GraphQL support is refused when the container is compiled, because the bundle's rules apply to HTTP operations only: set `api_platform.graphql.enabled: false` if `webonyx/graphql-php` is installed ([#640](https://github.com/components-web-app/api-components-bundle/pull/640))
- `info.version` in the Hydra and OpenAPI documents is the application's own version. The installed bundle's is at the new `GET /_/version` (`ROLE_CMS_ADMIN`, `private, no-store`): `version`, and `reference` (the commit, or `null`) ([#640](https://github.com/components-web-app/api-components-bundle/pull/640))
- `/usage` and `/move` take only named options from a component's `Get` (else its first item operation), such as its provider, formats, requirements and, for `/move`, its `security`; any other option on that operation no longer reaches them ([#640](https://github.com/components-web-app/api-components-bundle/pull/640))
- Each login is its own session, so logging out signs out that device only. Refresh token entities have a new nullable, unique `session_id` column: generate and run a migration. Everyone signs in once after the upgrade, when their current access token expires ([#643](https://github.com/components-web-app/api-components-bundle/pull/643))
- Changing or resetting a user's password, or disabling a user, ends all of that user's sessions however it is written, so they sign in again once their current access token expires, on the device that made the change too ([#643](https://github.com/components-web-app/api-components-bundle/pull/643))
- `RefreshTokenStorageInterface` is now `create(user, sessionId)`, `extend(user, sessionId): bool`, `expire(user, sessionId)`, `expireAll(user)` and `expireAllUsers()`. `extend()` must move the expiry of a live session in one atomic step and return false for any other; `expireAll()` no longer accepts `null` and is also called while Doctrine writes the user, so it must not flush the entity manager. `RefreshTokenRepository::findOneByUser()` is removed ([#643](https://github.com/components-web-app/api-components-bundle/pull/643))
- A component follows the pages and page data that hold it at any depth: one inside a container that page data holds is readable when that page data is, and one placed nowhere but held by another component's association is readable when that component is. A component nothing holds stays public ([#642](https://github.com/components-web-app/api-components-bundle/pull/642))
- Page and page data lists, and the Collection components showing them, apply `route_security`, as the route list does; a redirect names its target's page or page data, and `/redirects` a redirecting route, only to a caller who may read that route; a signed-in caller's page data responses, lists included, are `private, no-store` ([#642](https://github.com/components-web-app/api-components-bundle/pull/642))
- Listing components (`GET /component/…`) needs the publishable permission, like writing them, and is `private, no-store`. A Collection component that lists a component class follows the same rule. Reading one component is unchanged. A class whose list should be public sets the `publishable_permission` extra property to `false` on its `GetCollection` ([#643](https://github.com/components-web-app/api-components-bundle/pull/643))

### Added
- `GET {component}/usage` counts the components whose own Doctrine associations hold the component as `componentCount`, included in `total`, with one location each whose new `component` field is the holder's IRI ([#631](https://github.com/components-web-app/api-components-bundle/pull/631))
- `emails.from`, the sender of every email sent with no From of its own, the application's included; it defaults to `MAILER_EMAIL`, and a From in `framework.mailer.headers` wins over it ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))
- `user:create --cms-admin` and `--user-admin` create a `ROLE_CMS_ADMIN` or `ROLE_USER_ADMIN` user ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))
- `user.emails.user_enabled.default_redirect_path`, the login page the account enabled email links to, `/login` by default ([#637](https://github.com/components-web-app/api-components-bundle/pull/637))
- `symfony/mercure` 0.10 and `symfony/mercure-bundle` 0.7 are allowed. The bundle sets `mercure.clear_cookie_on_logout: false` on 0.7, because it expires its own subscriber cookie with the configured `SameSite` ([#639](https://github.com/components-web-app/api-components-bundle/pull/639))

### Changed
- A login whose stored password hash is outdated (a `migrate_from` hasher, or changed hasher options) saves a new hash: `UserRepository` is now Symfony's `PasswordUpgraderInterface`. It does not count as a password change, so no session ends ([#643](https://github.com/components-web-app/api-components-bundle/pull/643))
- Refreshing an access token applies the bundle's user checker, so a disabled user, or an unverified one with `deny_unverified_login`, is signed out when the access token expires ([#643](https://github.com/components-web-app/api-components-bundle/pull/643))
- Refreshing an access token supports lexik's default lcobucci encoder and JWS provider; with either replaced or decorated, the session ends when the access token expires and the reason is logged ([#643](https://github.com/components-web-app/api-components-bundle/pull/643))

### Fixed
- Admins receive a route's private (`?draft=1`) Mercure update: a route's topic holds its path, which the granted `/_/routes/:id` pattern never matched, so their subscriber cookie also grants `/_/routes//*\?draft=1` ([#623](https://github.com/components-web-app/api-components-bundle/pull/623))
- The Mercure subscriber cookie names each resource once, in at most two merged URL patterns plus the real-time topic, so it stays under the browser's 4096 bytes up to roughly 110 to 130 resources instead of about 12; what each user may receive is unchanged, `_metadata.mercureSubscribeTopics` on a user lists the merged patterns, a cookie still over the limit is logged as an error, and signed-in users get the smaller cookie at their next login or JWT refresh ([#624](https://github.com/components-web-app/api-components-bundle/pull/624))
- Bundle options accept `%env()%` and container parameters, typed and validated ones included (`secure_subscriptions`, `verify_on_register`, `deny_unverified_login`, `repeat_ttl_seconds`, `warm_after_flush.*`, `imagine.memory_limit`, `uploadable.*`, `fixtures.assets.store`); an invalid warm option or imagine memory limit from the environment is logged as an error when used ([#628](https://github.com/components-web-app/api-components-bundle/pull/628))
- `enabled_components` can switch off only `form` or only `collection` ([#628](https://github.com/components-web-app/api-components-bundle/pull/628))
- `refresh_token.options` are passed to an application's own `handler_id` service as its `$options` argument instead of failing the container build ([#628](https://github.com/components-web-app/api-components-bundle/pull/628))
- `user.email_links.default_origin`, `emails.logo_width`, `warm_after_flush.limit` and `warm_after_flush.requests_per_connection` accept their own default, `null`, written out ([#628](https://github.com/components-web-app/api-components-bundle/pull/628))
- When one flush changes several page data resources, as a `/move` between two of them does, the dynamic positions of every changed property are purged and published, not only those of the last one ([#629](https://github.com/components-web-app/api-components-bundle/pull/629))
- `GET /_/resource_manifest/{id}` with an id that is neither a route path nor a UUID is a 404 instead of a 500 ([#629](https://github.com/components-web-app/api-components-bundle/pull/629))
- The orphan scan no longer lists a component that only a live component's own Doctrine association holds (to-one or to-many), so deleting all orphans leaves it alone; a delete cascade never removes a component another component holds, and orphans that point at each other can be deleted ([#631](https://github.com/components-web-app/api-components-bundle/pull/631))
- A Mercure update an application publishes itself, such as a Turbo stream, plain text or JSON whose `@id` is not an IRI of this API, is published unchanged instead of throwing; an update naming a publishable resource that cannot be resolved is made private ([#630](https://github.com/components-web-app/api-components-bundle/pull/630))
- `mercure.hub_name`, or a default hub that is not named `default`, no longer fails to compile: the draft-aware decorator is attached to the configured hub and to the default hub ([#630](https://github.com/components-web-app/api-components-bundle/pull/630))
- Email subjects are plain text, so a website name such as `Tom & Jerry's` no longer arrives as `Tom &amp; Jerry&#039;s` ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))
- The username changed email no longer says the email address changed, and the verification, account enabled, welcome and password reset emails no longer assume the recipient asked for a change, registered or forgot their password ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))
- `user:create` reports an empty username or password and asks again instead of failing with a TypeError ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))
- `league/flysystem` is a requirement, not a development one, because the bundle's services use it ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))
- An embedded uploadable, publishable, page data or collection resource is always output with the bundle's own handling (`_metadata`, media objects), whatever its `id` and even when Doctrine has not loaded it yet ([#636](https://github.com/components-web-app/api-components-bundle/pull/636))
- An application object whose typed `$id` is not set yet can be serialized ([#636](https://github.com/components-web-app/api-components-bundle/pull/636))
- A route whose path ends in `/children` or `/redirects`, or contains `/resource_manifest/`, is read, used as a redirect target and listed in its manifest like any other ([#635](https://github.com/components-web-app/api-components-bundle/pull/635))
- The IRI of a route whose stored path holds a percent-encoded sequence (`/a%20b`) resolves: that `%` is written `%25` in its `@id`, topics and cache tags, every other path's IRI is unchanged, and a component position's `path` header is URL-decoded before the route lookup ([#635](https://github.com/components-web-app/api-components-bundle/pull/635))
- A write that changes which pages are public (a route's `liveAt`, a page's route, parent or `isReachableWithoutRoute`, a deleted page) also purges the cached routes, pages, page data, manifests, collections and components it affects below the written page ([#637](https://github.com/components-web-app/api-components-bundle/pull/637))
- A component removed from a position, a page data property or a page's groups, by a write or a `/move`, has its own cached response purged, with those of the components inside it ([#637](https://github.com/components-web-app/api-components-bundle/pull/637))
- The component position collection sends `Vary: path`, as its dynamic items depend on that header ([#637](https://github.com/components-web-app/api-components-bundle/pull/637))
- Behind a trusted proxy that strips a path prefix (`X-Forwarded-Prefix`), public Mercure updates are sent, and the bundle's other internal requests (a 412's body, a component's page data check) find their resource ([#639](https://github.com/components-web-app/api-components-bundle/pull/639))
- The public Mercure update of a published component that has a draft stays public when an admin's write sends it ([#639](https://github.com/components-web-app/api-components-bundle/pull/639))
- `GET {component}/usage` is a `GET` whatever order a component declares its operations in ([#640](https://github.com/components-web-app/api-components-bundle/pull/640))
- The OpenAPI document describes `/usage`, `/me`, file uploads and downloads and the bodies of `/_/http_cache/purge` and `/_/realtime`, lists the `/upload` collection paths, and has no empty paths for internal resources ([#640](https://github.com/components-web-app/api-components-bundle/pull/640))
- The cache warm sends non-ASCII characters in the `path` header percent-encoded as UTF-8 (`/café` is `/caf%C3%A9`), as the Nuxt module now does, so pages with accents in their path resolve their dynamic components and are warmed under the right key ([#635](https://github.com/components-web-app/api-components-bundle/pull/635))
- Logging out with an expired access token signs the user out, and an anonymous request to the logout path is a 200 that clears the cookies ([#643](https://github.com/components-web-app/api-components-bundle/pull/643))
- A Collection component applies the `security` of the list it shows with `use_symfony_listeners` too ([#643](https://github.com/components-web-app/api-components-bundle/pull/643))
- A response that clears the access token cookie is never given a refreshed one ([#643](https://github.com/components-web-app/api-components-bundle/pull/643))
- Changing a component's `uiComponent` or `uiClassNames` is no longer a 500 on PostgreSQL ([#641](https://github.com/components-web-app/api-components-bundle/pull/641))
- A user whose username has an upper-case accented letter (`Émile`) can sign in and is found by username on PostgreSQL ([#641](https://github.com/components-web-app/api-components-bundle/pull/641))
- A `maxComponents` or collection `perPage` larger than an integer column holds is a 422 instead of a database error, and so is a `GET /_/pages?isTemplate=` value that is not a boolean (it was a 500 on PostgreSQL and matched nothing elsewhere) ([#641](https://github.com/components-web-app/api-components-bundle/pull/641))

### Tooling
- CI runs the functional suite on PostgreSQL 16, and `FUNCTIONAL_DATABASE_URL` runs it on another database locally ([#641](https://github.com/components-web-app/api-components-bundle/pull/641))
- `composer.json` has no `conflict` entries left: the versions they named were already excluded by the requirements ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))
- The test and mutation testing instructions moved from the README to `CONTRIBUTING.md`, the README links the live documentation and has a quick start, and the unused `infection.json5.dist` is gone ([#633](https://github.com/components-web-app/api-components-bundle/pull/633))

## [2.0.0-alpha.49](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.48...2.0.0-alpha.49) - 2026-11-27

### Added
- `adminPreferences` on `AbstractUser`, a nullable JSON object (at most 4096 bytes of JSON) that only the user themselves reads (`/me` always carries it, and `GET` of their own IRI) and writes (their own `PATCH`, no `oldPassword`), never another user and never the users collection; an application must generate a migration for the new `admin_preferences` column ([#620](https://github.com/components-web-app/api-components-bundle/pull/620))

## [2.0.0-alpha.48](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.47...2.0.0-alpha.48) - 2026-11-26

### Fixed
- On API Platform versions that buffer HTTP cache purges until the response (`BufferedPurger`, api-platform/core#8869), the bundle purges through the unbuffered purger, so a failed purge after a write is still logged rather than a 500 and an explicit purge is still a 502 ([#618](https://github.com/components-web-app/api-components-bundle/pull/618))
- A page data class's to-many associations, and associations to a class that is not an API resource, are no longer page data properties, so writing an entity such an association holds no longer 500s ("SingleValuedAssociationField expected" on flush) and the page data metadata no longer lists them ([#617](https://github.com/components-web-app/api-components-bundle/pull/617))

## [2.0.0-alpha.47](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.46...2.0.0-alpha.47) - 2026-11-25

### Added
- `GET /_/layouts/{reference}` finds a layout by its `reference` as well as its UUID, the reference winning when both match, as for component groups; the response's `@id` stays the UUID IRI ([#615](https://github.com/components-web-app/api-components-bundle/pull/615))

### Fixed
- A request on a host that shares no registrable domain with the Mercure hub's public URL (a production alias, a tunnel) no longer 500s on login, JWT refresh, logout or a failed `/me`: no Mercure cookie is sent, a warning is logged, and only real-time is unavailable there ([#616](https://github.com/components-web-app/api-components-bundle/pull/616))

## [2.0.0-alpha.46](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.45...2.0.0-alpha.46) - 2026-11-25

### Breaking
- Every bundle check that needed `ROLE_ADMIN` (content writes and publishing by default, route `liveAt`, `isReachableWithoutRoute`, collaboration state, the realtime channel, component usage, the orphan reports and the purge endpoints) now needs `ROLE_CMS_ADMIN`; the bundle adds `ROLE_SUPER_ADMIN: [ROLE_ADMIN, ROLE_USER_ADMIN, ROLE_ALLOWED_TO_SWITCH]`, `ROLE_ADMIN: [ROLE_CMS_ADMIN]`, `ROLE_CMS_ADMIN: [ROLE_USER]` and `ROLE_USER_ADMIN: [ROLE_USER]` to `security.role_hierarchy`, merged into the application's own lists for the same roles, so existing admins and super admins keep their access ([#611](https://github.com/components-web-app/api-components-bundle/pull/611))
- `publishable.permission` and `routable_security` default to `is_granted('ROLE_CMS_ADMIN')`; `publishable` is no longer required, and `routable_security: null` must now be set explicitly to make a page no live route reaches public ([#611](https://github.com/components-web-app/api-components-bundle/pull/611))
- User management needs `ROLE_USER_ADMIN` instead of `ROLE_SUPER_ADMIN`: the `User:superAdmin` group, and every `AbstractUser` operation, whose `security` the bundle sets (list and create: `ROLE_USER_ADMIN`; read: that or the user themselves; edit: that and outranking the user, or the user themselves; delete: that and outranking the user), ANDed with an operation's own `security` unless the operation sets `extraProperties: ['user_admin_security' => false]` ([#611](https://github.com/components-web-app/api-components-bundle/pull/611))
- Assigning a role the signed-in user does not reach is a 422 on `roles`, and editing or deleting a user who reaches a role the caller does not is a 403 ([#611](https://github.com/components-web-app/api-components-bundle/pull/611))
- `http_cache.personalised_resource_classes`, `scheduled_expiry_resource_classes` and `purge_rendered_html_classes` always keep the CWA defaults; configured or prepended classes are added to them instead of replacing them ([#611](https://github.com/components-web-app/api-components-bundle/pull/611))

### Added
- `ComponentGroup.allowedComponentUi` restricts, per component collection IRI, the `uiComponent` values (`ui`) and `uiClassNames` entries (`styles`) a group's components may have: placing a component the group does not allow is a 422 on `component` (`to.componentGroup` for `/move`), and changing a placed component's UI or styles to a value one of its groups does not allow is a 422 on `uiComponent` or `uiClassNames`, a draft checked through its published component; `CwaFixtureBuilder` groups take `allowUi:`, `generate-fixtures` writes it and `make:rename-component` renames its keys ([#613](https://github.com/components-web-app/api-components-bundle/pull/613))

### Tooling
- The page JSON schema's `$ref` to the page data schema is a valid JSON pointer, which `justinrainbow/json-schema` 6.15 requires ([#613](https://github.com/components-web-app/api-components-bundle/pull/613))

### Fixed
- Normalizing a user no longer writes its reachable roles onto the entity, so a later flush in the same request cannot store them; `roles` in the output (including `/me`) is still every role the user reaches ([#611](https://github.com/components-web-app/api-components-bundle/pull/611))

## [2.0.0-alpha.45](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.44...2.0.0-alpha.45) - 2026-11-24

### Breaking
- A route path containing any whitespace, `?` or `#` is refused with a 422 on `path` (`route.path` for an embedded route) wherever a path is written: a route `POST` or `PATCH`, a redirect, an embedded route, a `cascadeChildPaths` rewrite, a page move and fixture route generation; the path is never normalised, and a stored path is not re-checked until it is changed ([#609](https://github.com/components-web-app/api-components-bundle/pull/609))

### Changed
- PHP 8.6 support: `ocramius/package-versions` is no longer required (the bundle version in the API docs comes from Composer's `InstalledVersions`), and `cocur/slugify` is required at `^4.8` ([#606](https://github.com/components-web-app/api-components-bundle/pull/606))

### Fixed
- A relation typed with an abstract class (a component, page data) given an IRI that matches no API resource route, such as `"component": "__new__"` on a collaboration state, a component position or a route, is refused with the status API Platform gives an IRI of a missing item (400, or a violation when denormalization errors are collected) instead of a 500 ([#608](https://github.com/components-web-app/api-components-bundle/pull/608))
- A cache warm that reaches its maximum time starts no new request and lets those in flight finish (each bounded by its timeout) instead of cancelling them, which the proxy logged as 500s; they count by their real outcome, so a warm can run up to `max_time + timeout` ([#607](https://github.com/components-web-app/api-components-bundle/pull/607))

### Tooling
- The unused `phpspec/prophecy` dev dependency is removed, so a dev install works on PHP 8.6 ([#606](https://github.com/components-web-app/api-components-bundle/pull/606))

## [2.0.0-alpha.44](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.43...2.0.0-alpha.44) - 2026-11-20

### Breaking
- A route's path must start with its nearest routed ancestor's path followed by `/` whenever its path, page or page data is written (a new route, a path `PATCH`, linking a route), else a 422 on `path` or `route.path`; existing routes are not re-checked until one of those is written ([#602](https://github.com/components-web-app/api-components-bundle/pull/602))

### Added
- `#[Silverback\RoutePrefix('/announcements')]` on a page data class puts a fixed prefix after the nearest routed ancestor's path in every route of that class written through the API, is applied by fixture route generation, and is advertised as `routePrefix` on the class's Hydra `supportedClass` ([#602](https://github.com/components-web-app/api-components-bundle/pull/602))
- Moving a page or page data to a new `parentPage`/`parentPageData` through the API rewrites its route under the new required start (keeping the part after the old one, else its last segment) and its routed descendants' routes, redirecting every old path; a page with no route moves its routed descendants; a taken or invalid new path is a 422 on the changed parent field and nothing is written ([#602](https://github.com/components-web-app/api-components-bundle/pull/602))

### Fixed
- A `cascadeChildPaths` route `PATCH` that would rewrite a descendant onto a path already in use is a 422 on `path` before anything is written ([#602](https://github.com/components-web-app/api-components-bundle/pull/602))

### Tooling
- `ResidentMemoryTest`'s fallback tests no longer fail when PHP allocates a memory chunk between two reads of its usage ([#602](https://github.com/components-web-app/api-components-bundle/pull/602))

## [2.0.0-alpha.43](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.42...2.0.0-alpha.43) - 2026-11-19

### Breaking
- `POST /_/routes/generate` is removed: the module builds a route's path itself and saves the route directly ([#594](https://github.com/components-web-app/api-components-bundle/pull/594))

### Added
- Creating a page or page data with an embedded new `route: {path, name?, liveAt?}` derives a missing `name` from the path, made unique with `-1`, `-2`…, and works for page data as well as pages; the response still carries `route` as an IRI ([#596](https://github.com/components-web-app/api-components-bundle/pull/596))

### Fixed
- A page's or page data's embedded route is validated: a taken or blank path, a taken name and every other Route rule is a 422 violation on `route.path` or `route.name`, never a database error ([#596](https://github.com/components-web-app/api-components-bundle/pull/596))

## [2.0.0-alpha.42](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.41...2.0.0-alpha.42) - 2026-11-17

### Added
- `GET /_/routes?pages[]=<page IRI>…` and `?pageData[]=<page data IRI>…` return the route of each listed page or page data (up to 100 values, more is a 422; `perPage=100` returns every match in one page), with the collection's usual visibility and caching ([#590](https://github.com/components-web-app/api-components-bundle/pull/590))
- A template page's `_metadata.pageDataCount` gives callers granted the publishable permission the number of page data of any class using it, on the item and in `GET /_/pages`, counted in one query per collection ([#589](https://github.com/components-web-app/api-components-bundle/pull/589))

### Changed
- The minimum API Platform 5.x version is 5.0.7, which sends every HTTP cache purge request and reports all failures, so one unreachable invalidation URL no longer stops purges to the others ([#592](https://github.com/components-web-app/api-components-bundle/pull/592))
- `Page` joins the `http_cache.personalised_resource_classes` defaults, so an authenticated `GET` of a page or the page collection is `private, no-store` ([#589](https://github.com/components-web-app/api-components-bundle/pull/589))

### Fixed
- A `Collection` component's default query parameters reach its resource's query parameter filters again on API Platform 5.0.8+, which no longer writes parameter values onto the operation it was given ([#592](https://github.com/components-web-app/api-components-bundle/pull/592))

### Tooling
- The purge failure tests hold on API Platform 5.0.7+, whose `PurgeFailedException` carries the transport error as `previous` instead of in its message ([#592](https://github.com/components-web-app/api-components-bundle/pull/592))

## [2.0.0-alpha.41](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.40...2.0.0-alpha.41) - 2026-11-12

### Breaking
- An uploadable resource's item upload (`POST {iri}/upload`) takes its `security`, `securityPostDenormalize` and `securityPostValidation` (with their messages) from the resource's `Patch`, else its `Put`, instead of its `Get`, and a resource with neither has no item upload route; the download still follows `Get` ([#584](https://github.com/components-web-app/api-components-bundle/pull/584))

### Fixed
- `GET /_/contexts/<ShortName>` (the JSON-LD context) no longer fails with a TypeError in the publishable response listener ([#583](https://github.com/components-web-app/api-components-bundle/pull/583))

### Tooling
- The Symfony NEXT CI leg keeps PHPUnit and ParaTest on their stable releases, so it tests the next Symfony rather than unreleased test tools ([#584](https://github.com/components-web-app/api-components-bundle/pull/584))
- The component position tests' set-up backdates the positions' `modifiedAt`, so a write under test always changes a stored value on Doctrine ORM 3.8, which skips an update whose only change is a `datetime` in the same second ([#586](https://github.com/components-web-app/api-components-bundle/pull/586))

## [2.0.0-alpha.40](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.39...2.0.0-alpha.40) - 2026-10-31

### Breaking
- Writing CWA content (pages, layouts, routes, component groups and their order, component positions, every component including `/move`, and every page data class, project classes included) requires `publishable.permission` (or the class's `#[Publishable(isGranted:)]`), ANDed with any `security` the operation already has; opt an operation or resource out with `extraProperties: ['publishable_permission' => false]`. Form `/submit` stays public ([#579](https://github.com/components-web-app/api-components-bundle/pull/579))
- An email change's confirmation link goes to the new address instead of the current one, and setting `newEmailAddress` needs the signed-in user's current password as `oldPassword` on API writes and in `NewEmailAddressType` (a super admin enters their own; a cancel needs none) ([#580](https://github.com/components-web-app/api-components-bundle/pull/580))

### Added
- `emails.logo` (a Twig path, default the bundle's logo) and `emails.logo_width` (pixels, optional) set the logo at the top of every email the bundle sends, whose alt text is now the `website_name` instead of `Logo` ([#576](https://github.com/components-web-app/api-components-bundle/pull/576))
- A notice to the current address when an email change is requested, with the new address masked and no link; `user.emails.change_email_notice` sets its subject or disables it ([#580](https://github.com/components-web-app/api-components-bundle/pull/580))

### Fixed
- A user referenced by IRI from another resource's write is no longer processed as a new registration, which reset their `emailAddressVerified` ([#575](https://github.com/components-web-app/api-components-bundle/pull/575))
- A `plainPassword` set through the API is validated (6 to 4096 characters, 422 on `plainPassword`) before it is hashed, and setting a password no longer marks the email address verified; only a password reset does ([#577](https://github.com/components-web-app/api-components-bundle/pull/577))
- User lookups trim the identifier, so a username or email address with a trailing space (a mobile keyboard's) still signs in and still finds the user for password reset and resend verification ([#578](https://github.com/components-web-app/api-components-bundle/pull/578))

## [2.0.0-alpha.39](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.38...2.0.0-alpha.39) - 2026-10-30

### Added
- `uuid_uri_variables.accept_any_identifier`: resource classes (matched exactly) whose item identifier reaches their own provider when it is not a UUID, as for routes, component groups and forms, e.g. a `Page` looked up by `reference` ([#568](https://github.com/components-web-app/api-components-bundle/pull/568))

## [2.0.0-alpha.38](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.37...2.0.0-alpha.38) - 2026-10-30

### Fixed
- An item URL whose id is not a valid UUID is a 404 instead of a 500 (Doctrine `ValueNotConvertible`, logged at critical); only routes (by path), component groups (by reference) and forms (`password_reset`) still accept an identifier that is not a UUID ([#566](https://github.com/components-web-app/api-components-bundle/pull/566))

## [2.0.0-alpha.37](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.36...2.0.0-alpha.37) - 2026-10-22

### Breaking
- A new table `collaboration_state` for the collaboration state store: run `doctrine:migrations:diff` and migrate before deploying ([#564](https://github.com/components-web-app/api-components-bundle/pull/564))

### Added
- Collaboration state store for Yjs: `/_/collaboration_states` (admin only, `private, no-store`, never on Mercure) keeps a base64 `state` up to 8 MiB and an unchecked `htmlHash` per component or page data and `field`, filtered with `?component=<iri>&field=…` or `?pageData=<iri>&field=…`, versioned with `If-Match`/412 like components; a draft of a published component shares its published component's state, and deleting a component or page data deletes its states ([#564](https://github.com/components-web-app/api-components-bundle/pull/564))

## [2.0.0-alpha.36](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.35...2.0.0-alpha.36) - 2026-10-22

### Breaking
- Components and page data have a new Doctrine `#[ORM\Version]` column `resource_version` on `abstract_component` and `abstract_page_data` (integer, default 1): run `doctrine:migrations:diff` and migrate before deploying ([#562](https://github.com/components-web-app/api-components-bundle/pull/562))

### Added
- Optimistic concurrency for components and page data: each row's `_metadata.version` rises on every write and is on both Mercure updates, a signed-in response carries it as a strong `ETag` (and is `private, no-store`), and a `PATCH`, `PUT` or `DELETE` with a stale `If-Match`, an `If-Match` on a write redirected from a published IRI to its existing draft, a write that loses a race at commit, or the losing first edit of a published resource is 412 with the current resource as the body. A new draft starts at version 1. The order PATCH and `/move` ignore `If-Match`. Cross-origin apps must expose `ETag` and allow `If-Match` in their CORS config ([#562](https://github.com/components-web-app/api-components-bundle/pull/562))

## [2.0.0-alpha.35](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.34...2.0.0-alpha.35) - 2026-10-21

### Added
- `POST /_/realtime`, an admin real-time channel: an admin's `{clientId, event, iri?, data?}` (16 KB at most) is published privately, with no SSE type, as a `CwaRealtimeEvent` with `"v": 1` on one site-wide topic that only admins' subscriber cookies grant; nothing is stored. JSON accepts any event, `text/plain` (`navigator.sendBeacon`) only a presence event whose `data.state` is `left`, anything else is 415; 422 per invalid field, 413 over 16 KB, 403 for a cross-site `text/plain` body (`Sec-Fetch-Site`; a cross-site JSON body is left to CORS), 429 with `Retry-After` (the longer wait) past either limit: a burst of 20 or 10 a second per user and client, and 60 or 30 a second per user across their clients. The publish is bounded at 1 s with no retries on a copy of the hub's own HTTP client, and a failed or timed-out publish is logged and still 202. `realtime.enabled: false` removes the endpoint (404) and its subscriber grant; it must be a literal boolean, not an env var. Its limiters' pool is a `framework.cache.pools` entry an application can point at another adapter. A write carrying `X-CWA-Client-Id` echoes `_metadata.lastWrite: {clientId, userId, at}` (`at` the server's time with milliseconds) in the writer's response and the private `?draft=1` update, never the public one ([#560](https://github.com/components-web-app/api-components-bundle/pull/560))

### Changed
- `symfony/rate-limiter` (`^7.4 || ^8.1`) is now a runtime requirement, for the real-time channel's limit ([#560](https://github.com/components-web-app/api-components-bundle/pull/560))

## [2.0.0-alpha.34](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.33...2.0.0-alpha.34) - 2026-10-20

### Added
- `warm-http-cache --requests-per-connection=N` and `http_cache.warm_after_flush.requests_per_connection` send `Connection: close` on every Nth warm request, so a warm through a Kubernetes Service spreads across its pods instead of staying on a few keep-alive connections; off by default ([#554](https://github.com/components-web-app/api-components-bundle/pull/554))

### Changed
- A resource manifest preloads each publishable component's draft link and a swapped-in draft's groups with its component tree: its query count no longer grows with the number of publishable components or drafts (one id and type query per owner level and one query per publishable class present, instead of one per component and per draft) ([#555](https://github.com/components-web-app/api-components-bundle/pull/555))

## [2.0.0-alpha.33](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.32...2.0.0-alpha.33) - 2026-10-20

### Breaking
- A `route_security` `route` pattern matches letters only in the same case and every other character byte for byte, in `RouteVoter` and the route list alike: `/User-Area*` no longer restricts `/user-area/x`; a database other than PostgreSQL, MySQL, MariaDB or SQLite is refused when the list applies a rule ([#546](https://github.com/components-web-app/api-components-bundle/pull/546))

### Added
- `silverback:api-components:maintenance on|off|status` turns the `maintenanceModeEnabled` site config on or off for deploys, then purges `cwa-html` and the site config tags explicitly (exit 1 when the purge or the database fails, 2 for an invalid state); it touches only the site config table, and a site config write no longer looks up `Collection` components ([#550](https://github.com/components-web-app/api-components-bundle/pull/550))

### Changed
- A resource manifest loads its component tree before normalizing it, one fetch-joined query per owner level (pages, layouts, then each level of components) instead of one query per group, position and component ([#548](https://github.com/components-web-app/api-components-bundle/pull/548))
- A resource manifest neither counts each publishable component's locations nor validates it for publishing, since neither reaches its body: no `COUNT` per component and page data property and no published-group validation while building one ([#551](https://github.com/components-web-app/api-components-bundle/pull/551))
- A stored imagine variant costs one storage check, not two: `ImagineFilterGenerator` resolves it through the cache manager instead of liip's `FilterService::getUrlOfFilteredImage()`, which checked `isStored()` again, and generates an unstored one with a forced `warmUpCache()` ([#545](https://github.com/components-web-app/api-components-bundle/pull/545))
- Reading an uploadable resource queries its stored file's file info once per path, the original and every imagine variant together, instead of once for the original and once per filter; `ImagineFilterResult::$generated` tells a variant generated in the call, whose row is then read again ([#547](https://github.com/components-web-app/api-components-bundle/pull/547))
- A resource manifest builds no media objects for uploadable resources, since none reach its body: no storage call and no file info query per image or imagine variant while building one, and no file info row or variant written as a side effect ([#544](https://github.com/components-web-app/api-components-bundle/pull/544))

### Fixed
- The route list and `RouteVoter` agree on `route_security` for every path on PostgreSQL, MySQL and MariaDB: the list compared through `LOWER()` and the column collation, so it hid routes such as `/üser-area/x` (MySQL folds accents) or a path with the Kelvin sign that the voter still served by IRI ([#546](https://github.com/components-web-app/api-components-bundle/pull/546))
- `GET {component}/usage` lists in `renderedOn` only the page data where a dynamic position's fallback renders: a page data whose property for that position (or one on the way up a nested chain) holds a component is left out, and `renderedOnCount` follows ([#543](https://github.com/components-web-app/api-components-bundle/pull/543))

### Tooling
- A CI job runs `RouteExtensionTest` on PostgreSQL 16, MySQL 8.0 and MariaDB 10.11 (`ROUTE_EXTENSION_DATABASE_URL`) ([#546](https://github.com/components-web-app/api-components-bundle/pull/546))

## [2.0.0-alpha.32](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.31...2.0.0-alpha.32) - 2026-10-19

### Breaking
- `GET {component}/usage` is `ROLE_ADMIN` only: anonymous callers get 401 and other users 403, where anyone who could read the component used to get the counts ([#539](https://github.com/components-web-app/api-components-bundle/pull/539))
- A `route_security` `route` pattern matches the whole path, with `*` as its only wildcard, in `RouteVoter` and the route list alike: a pattern without a leading `*` no longer matches mid-path (add one to keep the old behaviour, e.g. `*/user-area*`), `%` and `_` are literal in the list too, and ASCII letters match regardless of case ([#538](https://github.com/components-web-app/api-components-bundle/pull/538))

### Added
- `GET {component}/usage` lists, for admins, where the component is used: one location per counted position or page data property, with the layout it is in or the pages and page data it renders on through templates and nested components, capped at 50 locations and 20 pages each with exact counts; the response is never stored by a shared cache ([#535](https://github.com/components-web-app/api-components-bundle/pull/535))
- `POST {component IRI}/move` moves a component between component positions and page data component properties in one request and one flush, with the same validation and security as the separate writes; a moved position keeps its IRI and a position moved into a property is removed without deleting its component ([#533](https://github.com/components-web-app/api-components-bundle/pull/533))

### Fixed
- `generate-fixtures` exits 1 naming the path, instead of reporting success, when its output directory is missing or not writable (checked before anything is exported) or when the class, the asset manifest or a readable asset copy cannot be written ([#536](https://github.com/components-web-app/api-components-bundle/pull/536))

### Tooling
- Tests pin the upload, orphaned file, imagine variant and stored-file constraint behaviours and the fixture load, `generate-fixtures` option and `make:rename-component` console behaviours that #516 lists as unasserted; `MockClientCallback` records PURGE requests for console runs ([#534](https://github.com/components-web-app/api-components-bundle/pull/534))
- Tests pin the security, publishable and route behaviour no test asserted (#516): unit tests for `RouteVoter`'s literal `route_security` matching, `RouteExtension` and `PublishableExtension` on a real query, `RouteLiveResolver`'s per-request memo, `ComponentVoter`'s fall-through and `RouteNormalizer`'s redirect reflection and pruning; functional tests for `route_security` on the route collection, the `/me` cookies, the go-live cache cap's lower bound and a collection default reaching a `QueryParameter` filter ([#532](https://github.com/components-web-app/api-components-bundle/pull/532))
- Tests pin the page, layout and manifest behaviour #516 listed as unasserted: the case-insensitive `isTemplate` filter, the cache caps' lower bounds and `max-age`, the emptied OpenAPI paths, the manifest's tree shape, a static position's metadata and `Vary`, the cycle guard on manifest purges, and every page data resolution outcome the profiler records ([#529](https://github.com/components-web-app/api-components-bundle/pull/529))
- Functional and unit tests pin user and cookie behaviour no test asserted: each login cookie's own attributes, both cookies cleared on an expired token, `refresh-tokens:expire` per user and for all, `user:create` options, the user `PUT` response and its notifications, and the JWT listeners' profiler records ([#528](https://github.com/components-web-app/api-components-bundle/pull/528))
- Ported functional tests are named for what they do, the security test for a component in a restricted static route and a public page data route places the same component in both, and the max-components edit and move tests assert the result as well as the status ([#527](https://github.com/components-web-app/api-components-bundle/pull/527))
- Tests pin behaviour no test asserted yet: orphan liveness through a placed owner and deduplicated delete lists, Mercure publish failures from the HTTP client (logged) and from an invalid JWT (thrown), the warm's request headers, combined purge options, the order endpoint's cache tags and 422 messages, draft usage counts, delete cascades for group owners and routables, and the usage and order as request data ([#530](https://github.com/components-web-app/api-components-bundle/pull/530))

## [2.0.0-alpha.31](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.30...2.0.0-alpha.31) - 2026-10-19

### Fixed
- A position or page data component property written with a draft that has a published version (by any client, fixture or Doctrine write) stores the published component, so publishing the draft no longer empties it; a never-published draft is stored as it is, and `generate-fixtures` reads such a reference in an older database as the published component and reports it ([#523](https://github.com/components-web-app/api-components-bundle/pull/523))
- A component `PATCH` that adds a new embedded component position no longer fails with a 500 for a missing `createdAt` ([#523](https://github.com/components-web-app/api-components-bundle/pull/523))
- A component group given a draft of a published component as its owner (including an admin's published IRI that resolves to the draft) is owned by the published component, a component field written with such a draft stores the published component, publishing a draft keeps the groups its published component owns and adds the draft's own instead of orphaning them, and the fixture builder and `generate-fixtures` follow the same rule ([#524](https://github.com/components-web-app/api-components-bundle/pull/524))

### Tooling
- Infection mutates against the `unit` testsuite only again, collecting its own unit-only coverage, so the full run on `main` finishes with nothing skipped for time; Codecov still gets both suites' coverage. The Imagine memory-limit tests set limits above the memory already in use, so they hold in Infection's random-order initial run, and a unit test pins `DataUriFile`'s temporary path, whose escaped mutants wrote `.png` into the checkout ([#525](https://github.com/components-web-app/api-components-bundle/pull/525))
- Both PHPUnit suites run in parallel with `brianium/paratest`, locally and in every CI test step but the coverage leg (4 processes), each process with its own test app cache and log directory; `simple-phpunit` is no longer used ([#522](https://github.com/components-web-app/api-components-bundle/pull/522))
- `justinrainbow/json-schema` `^6.4` for the functional tests' schema checks, which now enforce `const`; the boilerplate `$id`s that broke `$ref` resolution are removed from the schema files, and the validation error schema expects API Platform's `ConstraintViolation` type ([#519](https://github.com/components-web-app/api-components-bundle/pull/519))
- Functional tests pin what the module's clone and "Delete from all locations" rely on: a clone is the same component IRI in a new position, validated like any placement, and `GET {component}/usage` counts positions across groups plus page data properties, a published component and its draft as one ([#523](https://github.com/components-web-app/api-components-bundle/pull/523))

## [2.0.0-alpha.30](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.29...2.0.0-alpha.30) - 2026-10-18

### Fixed
- A component can no longer be placed inside its own subtree: a position whose component would contain its own group, at any depth (a published component and its draft counting as one), is a 422 on `component`, and giving a component group an owner from inside it is a 422 on `components`; `ComponentVoter` no longer recurses forever on such a cycle already in the database ([#503](https://github.com/components-web-app/api-components-bundle/pull/503))

### Tooling
- PHPUnit functional tests on API Platform's `ApiTestCase` (`tests/Functional`, testsuite `functional`) with an in-memory SQLite database per process and a debug-kernel group; `health.feature` and the HTTP cache and rendered HTML purge operation features ported from Behat; both PHPUnit configs fail on Risky; the functional suite runs on every Behat CI leg and in Infection ([#505](https://github.com/components-web-app/api-components-bundle/pull/505))
- Behat is removed: every feature is a PHPUnit functional test, CI runs PHPUnit only and Codecov waits for the one coverage upload; the assets and the golden scaffold moved from `features/` to `tests/Functional/assets` and `tests/Functional/Fixture/scaffolds` ([#517](https://github.com/components-web-app/api-components-bundle/pull/517))
- The test environment resolves Symfony 8.1 on the 8.1 legs, no longer capped at 7.4 by Behat's dependencies; `symfony/yaml` and `symfony/translation` are now direct dev dependencies ([#517](https://github.com/components-web-app/api-components-bundle/pull/517))

## [2.0.0-alpha.29](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.28...2.0.0-alpha.29) - 2026-10-18

### Breaking
- `ComponentVoter` and `AnonymousResourceReader` take the new `SubRequestKernel` (`silverback.api_components.helper.sub_request_kernel`) instead of the HTTP kernel, and `AnonymousResourceReader` no longer takes the stopwatch ([#501](https://github.com/components-web-app/api-components-bundle/pull/501))

### Changed
- Requires `api-platform/core` `^4.4.5 || ^5.0.4`, which reset the skolem IRI converter between requests themselves ([api-platform/core#8681](https://github.com/api-platform/core/pull/8681)); `ApiPlatformCompilerPass` no longer adds that `kernel.reset` tag ([#500](https://github.com/components-web-app/api-components-bundle/pull/500))

### Fixed
- With a debug stopwatch (dev and test), a write whose Mercure update makes an anonymous read no longer fails with a 500 "Event \"api_platform.processor.write\" is not started": a sub-request whose stopwatch section is left open, because it threw, or because the profiler reported itself disabled partway through it (`framework.profiler.collect: false`), now has that section closed ([#501](https://github.com/components-web-app/api-components-bundle/pull/501))

## [2.0.0-alpha.28](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.27...2.0.0-alpha.28) - 2026-10-18

### Changed
- The Mercure subscriber cookie and the token in it both expire after `refresh_token.ttl`, instead of a 10-year cookie carrying a token of `mercure.default_cookie_lifetime` (usually one hour), which no longer applies to the cookie the bundle builds ([#499](https://github.com/components-web-app/api-components-bundle/pull/499))

## [2.0.0-alpha.27](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.26...2.0.0-alpha.27) - 2026-10-18

### Breaking
- Admins (the publishable permission) are now granted `<pattern>\?draft=1` for every Mercure resource class, which carries the writer's view privately; an application routing `Symfony\Component\Mercure\Update` to an async transport must also route `Silverback\ApiComponentsBundle\Message\PublishMercureUpdatesMessage`, which carries a resource's public and private updates in order ([#497](https://github.com/components-web-app/api-components-bundle/pull/497))

### Changed
- Requires `symfony/expression-language` `^7.4.21 || ^8.1.9`, the releases that fix CVE-2026-109449 ([#496](https://github.com/components-web-app/api-components-bundle/pull/496))

### Fixed
- A component position, its `_metadata.staticComponent` and the manifest no longer expose a publishable component that is not published yet to a caller who cannot see drafts (the `component` key is absent); the response still carries the component's cache tag, expires when a scheduled component goes live, and a change to the component's publication date purges and publishes the positions holding it and the manifests placing it ([#493](https://github.com/components-web-app/api-components-bundle/pull/493))
- Logout, an invalid or expired JWT and a failed `/me` expire the Mercure subscriber cookie instead of issuing a new one; a failed `/me` expires it whenever the request carries it, and sets no Mercure cookie when the request carries none ([#495](https://github.com/components-web-app/api-components-bundle/pull/495))
- A Mercure update no longer publishes the writer's view on the public topic: the public payload is an anonymous `GET` of the resource, and the writer's view follows privately on `?draft=1`; when anonymous callers cannot read the resource, a public delete `{"@id"}` goes out only if the write itself hid it (a publication date or a route's `liveAt` moved to the future or cleared, a page's route unset or its parent changed), otherwise nothing is published publicly ([#497](https://github.com/components-web-app/api-components-bundle/pull/497))
- A JWT refreshed on a request that makes a sub-request is set on the main response, not on the sub-request's, and normalizing a component position no longer leaves the draft on the managed entity ([#497](https://github.com/components-web-app/api-components-bundle/pull/497))

## [2.0.0-alpha.26](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.25...2.0.0-alpha.26) - 2026-10-18

### Fixed
- `generate-fixtures` into a local fixture asset store keeps an asset its previous manifest listed while another manifest in the same directory still lists it, and deletes nothing when such a manifest is invalid ([#490](https://github.com/components-web-app/api-components-bundle/pull/490))
- `warm-http-cache --accept-encoding=br` exits 2 and a `br` warm after a flush logs an error and requests nothing when the brotli PHP extension is missing, and a route or manifest body the warm cannot decode counts as failed with its reason instead of being skipped silently ([#491](https://github.com/components-web-app/api-components-bundle/pull/491))

## [2.0.0-alpha.25](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.24...2.0.0-alpha.25) - 2026-10-17

### Added
- `POST /_/http_cache/purge` takes an optional body `{"paths": [...], "tags": [...]}` (either or both) and purges only those tags, as `purge-http-cache --path/--tag` does; only a request with no body flushes, and any other body is a 422 ([#487](https://github.com/components-web-app/api-components-bundle/pull/487))
- `http_cache.warm_after_flush` (off by default): after a successful full flush, dispatch a bounded warm of the public routes for `gzip` and `br` as `WarmHttpCacheMessage`s on `messenger.default_bus`; route the message to an async transport ([#487](https://github.com/components-web-app/api-components-bundle/pull/487))

### Changed
- `purge-http-cache`'s description presents the full flush as a last resort and points at `--path` and `--tag` ([#487](https://github.com/components-web-app/api-components-bundle/pull/487))

### Fixed
- `redirectTo()` on a scaffold page or page data refuses a redirect to the page's own route, naming the page and the route ([#485](https://github.com/components-web-app/api-components-bundle/pull/485))
- `prune-fixture-assets` reports a storage error from listing or deleting, with the assets it had already deleted, and exits 1 instead of crashing ([#485](https://github.com/components-web-app/api-components-bundle/pull/485))
- `generate-fixtures` into a local fixture asset store deletes only the assets the same scaffold's previous manifest listed and the new one does not, so scaffolds sharing a folder no longer delete each other's assets ([#486](https://github.com/components-web-app/api-components-bundle/pull/486))

## [2.0.0-alpha.24](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.23...2.0.0-alpha.24) - 2026-10-17

### Breaking
- Requires `@cwa/nuxt` 2.0.0-alpha.19, which includes [cwa-nuxt-module#400](https://github.com/components-web-app/cwa-nuxt-module/issues/400): an earlier module reorders by writing `sortValue`, which is now ignored ([#480](https://github.com/components-web-app/api-components-bundle/pull/480))
- `sortValue` on a component position is read-only on the API: a value in a request body is ignored, and with `after`/`before` it is a 422; the server places every insert, move and reorder by one rule that keeps the most values it can and leaves every value unique ([#480](https://github.com/components-web-app/api-components-bundle/pull/480))
- `ComponentPositionSortValueHelper` (`silverback.helper.component_position_sort_value`) and `ComponentPosition::getSortCollection()` are removed; `ComponentPositionOrderer` replaces the helper, and `ComponentPositionNormalizer` no longer takes it. `ComponentPositionValidator` takes the new `ComponentPositionIriResolver` ([#480](https://github.com/components-web-app/api-components-bundle/pull/480))

### Added
- `after`/`before` (a position IRI) on a component position created on its own, embedded in a component write, or patched into or within a group: it goes right after or before that position, and an anchor that is not a position of the group is a 422 on that field ([#480](https://github.com/components-web-app/api-components-bundle/pull/480))
- `PATCH /_/component_groups/{id}/order` (`application/merge-patch+json`) with `{"componentPositions": [iri, …]}` reorders a group in one request (positions left out follow their predecessor), and it and `GET` on the same path return `{componentGroup, componentPositions: [iri, …], sortValues: {iri: int}}` for every position the group lists, in order ([#480](https://github.com/components-web-app/api-components-bundle/pull/480))
- `silverback:api-components:delete-stored-files <filesystem> [<path>]` deletes every stored file under a path of a filesystem (`--all` for the whole filesystem, `--dry-run`); `--only-if-value` with `--matching` runs it only when a caller-supplied value, such as the adapter's path prefix, matches a pattern ([#478](https://github.com/components-web-app/api-components-bundle/pull/478))

### Changed
- `CwaFixtureBuilder` gives positions sort values from 0 in steps of 1, as the API does, instead of from 10 in steps of 10 ([#479](https://github.com/components-web-app/api-components-bundle/pull/479))
- Positions sharing a `sortValue` are ordered by id ([#480](https://github.com/components-web-app/api-components-bundle/pull/480))

## [2.0.0-alpha.23](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.22...2.0.0-alpha.23) - 2026-10-16

### Breaking
- `UploadedDataUriFile`'s constructor no longer takes `$error` and `$test`: a decoded data URI is always a valid upload ([#459](https://github.com/components-web-app/api-components-bundle/pull/459))
- `OrphanedFileDetector` takes the `PublishableAttributeReader` (`$publishableAttributeReader`) ([#459](https://github.com/components-web-app/api-components-bundle/pull/459))
- `ComponentPositionValidator` and `ComponentGroupNormalizer` take the new `ListedComponentPositions` helper (`silverback.api_components.helper.listed_component_positions`) ([#467](https://github.com/components-web-app/api-components-bundle/pull/467))
- `GenerateFixturesCommand` takes the `FixtureAssetStoreFactory` (`silverback.api_components.fixture.asset_store_factory`) as its second argument ([#466](https://github.com/components-web-app/api-components-bundle/pull/466))

### Added
- `maxComponents` on a component group (`null`, the default, is unlimited; otherwise a positive integer), read and written with `allowedComponents`: a position created in, or moved into, a group that already lists that many positions is refused with a 422 on `componentGroup` naming the limit, also when the position is created inside a component write. A dynamic page data position counts as one, a published component with its draft as one, and a position hidden by `allowedComponents` not at all. Setting a limit below what a group holds removes nothing; the group takes no more until it is under the limit, and its positions can still be moved within it. `group(..., max: n)` in `CwaFixtureBuilder`, and `generate-fixtures` writes it. Upgrade step: new `max_components` column on `component_group`; generate and run a migration ([#467](https://github.com/components-web-app/api-components-bundle/pull/467))
- `#[UploadedImage]`, an `Assert\Image` for upload fields that skips the image checks for an SVG (`allowSvg: false` refuses one), takes its `maxPixels` from the new `uploadable.image_max_pixels` (default 30,000,000) when it sets none, and says the limit with an approximate width x height; the orphaned files report checks it the same way ([#456](https://github.com/components-web-app/api-components-bundle/pull/456))
- A fixture asset store for `generate-fixtures` (`fixtures.assets`: a `local` folder or a `flysystem` adapter and prefix, or `--assets-store`/`--assets-dir` for one run): each uploaded file is stored once under its SHA-256, listed in a `<Scaffold>.assets.json` manifest beside the class, and loaded with `$cwa->asset('<hash>')` through the same store, so a large site's files can stay out of the repository; with nothing configured the scaffold keeps readable copies beside it as before ([#466](https://github.com/components-web-app/api-components-bundle/pull/466))
- Generating into a local asset store deletes the assets its manifest no longer lists; `silverback:api-components:prune-fixture-assets <manifest>...` (`--dry-run`) deletes from any store the assets that none of the given manifests lists ([#466](https://github.com/components-web-app/api-components-bundle/pull/466))
- `redirectTo(routeName)` on a scaffold's page or page data makes its own route redirect to a named route, resolved after route generation and before the callbacks; an `--append` load never changes the redirect of a route that already exists ([#468](https://github.com/components-web-app/api-components-bundle/pull/468))
- `CwaFixtureBuilder` takes a `PageBuilder` or `PageDataBuilder` as a route target: `linkRoute(property, page:)`, `redirect(path, to:)` and `linkIri()`'s `route:`, `page:` and `pageData:` ([#474](https://github.com/components-web-app/api-components-bundle/pull/474))

### Changed
- `generate-fixtures` writes byte-identical stored files once in its default `assets/` output, under the name of the first, and every `new File(...)` for them names that asset ([#470](https://github.com/components-web-app/api-components-bundle/pull/470))

### Fixed
- A component written with a new position inside it (`"componentPositions": [{"componentGroup": …}]`, as the module adds a component) is checked against the group's `allowedComponents` and `#[ExplicitAllowOnly]`, as a position created on its own is ([#467](https://github.com/components-web-app/api-components-bundle/pull/467))
- A base64 or data-URI upload to a field with a `File` or `Image` constraint was refused with "The file could not be uploaded." instead of being validated ([#459](https://github.com/components-web-app/api-components-bundle/pull/459))
- The orphaned files scan reads an SVG's size as Symfony's `Image` constraint does (`viewBox` fallback, length units), also when file info is cached ([#459](https://github.com/components-web-app/api-components-bundle/pull/459))
- The orphaned files scan checks a row with a publication date against its field's publish-group constraints too (`{ShortName}:published` or the class's `validationGroups`), as publishing does ([#459](https://github.com/components-web-app/api-components-bundle/pull/459))
- A `#[Timestamped]` entity a scaffold saved only through `$cwa->persist()`, or that a page data or component field held, was inserted with no `createdAt`/`modifiedAt`, failing the load on a NOT NULL column ([#463](https://github.com/components-web-app/api-components-bundle/pull/463))
- `doctrine:fixtures:load` generated every imagine variant of every loaded image in one process (5.5 GB for 710 images), because each flush serialized the new resources for Mercure; a fixture load now propagates no update, flushes the HTTP cache once at the end, and says to run `silverback:api-components:imagine:generate` ([#465](https://github.com/components-web-app/api-components-bundle/pull/465))
- `generate-fixtures` left out, without a report, the redirect of a route that belongs to a page or page data; it is now written as `->redirectTo()`, or reported when its target is not part of the site ([#468](https://github.com/components-web-app/api-components-bundle/pull/468))

### Tooling
- Codecov waits for both coverage uploads (`phpunit` and `behat`) before posting its statuses and comment, so `codecov/project` no longer fails on partial coverage mid-run ([#473](https://github.com/components-web-app/api-components-bundle/pull/473))

## [2.0.0-alpha.22](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.21...2.0.0-alpha.22) - 2026-10-16

### Breaking
- `GenerateFixturesCommand` takes the new `ScaffoldGenerator` service (`silverback.api_components.fixture.scaffold_generator`) instead of the six collaborators it used to build the scaffold itself ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))
- `nested()` on a page or page data adds a closure instead of replacing the previous one, and `PageBuilder::nested()` returns the builder ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))
- A component builder with no groups, and a draft, is persisted with the positions instead of in the first phase; a component builder with groups is persisted after the `nested()` closures whenever the scaffold has one ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))

### Added
- `ComponentBuilder`/`PageDataBuilder::linkIri()` writes the IRI of a page, layout, page data or route of the scaffold into a field, or a key of an array field, at load time; `generate-fixtures` emits it for such IRIs instead of copying an id that will not exist after the reload ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))
- `CwaFixtureBuilder::publish()`, `ComponentBuilder::draft()`, `ComponentBuilder`/`PageDataBuilder::linkRoute()` and `PageBuilder::reachableWithoutRoute()` for hand-written and generated scaffolds (`linkRoute()` also inside `afterRoutes()` and `onRoutesCreated()`); every route the builder creates or keeps can be named in `getRoute()` and `redirect(to:)`; `generate-fixtures --keep-timestamps` writes every publish and go-live date exactly ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))

### Changed
- `generate-fixtures` writes the scaffold a developer would write by hand: a method per layout, page and page data (children called from their parent's `nested()`), named variables and properties instead of `$c[]`/`$g[]`, `linkRoute()` next to each component, a named `uiComponent:`, variables named from the first heading of a component with no label, `publish()` instead of a past date, `draft()` instead of `afterRoutes()`, long HTML split at block tags or written as a nowdoc without changing a byte, and plain lists ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))
- The `make:cwa-scaffold` skeleton is written in the same style, with a navigation link (`--link-class`, default `App\Entity\NavigationLink`) linked to the home route, left out when the class is not a component with a writable `label` (a public property or `setLabel()`) and `route`, and published only when it is publishable ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))
- An `--append` load summary counts the scaffold positions of kept groups, and a route name the builder cannot resolve names the `linkRoute()` owner or redirect and the routes of the load ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))

### Fixed
- A kept route with no `routeName:` is also registered under the name derived from its path, so a generated scaffold's `linkRoute()` resolves in an `--append` load ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))
- A `nested()` declared inside a nested closure was never run ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))
- An `--append` load created a duplicate of a component with its own group declared outside a `nested()` closure and placed only in a kept group of a nested page ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))
- `generate-fixtures` exports a stored file under the name its reload is stored under (lowercase, extension from the content type), so a file uploaded under a PHP temp name such as `phpGPCPOl` no longer changes name between generations ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))
- `generate-fixtures` wrote two `use` lines with the same short name (a fatal error) for two classes sharing one, and dropped a group owned by a draft without reporting it ([#453](https://github.com/components-web-app/api-components-bundle/pull/453))

## [2.0.0-alpha.21](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.20...2.0.0-alpha.21) - 2026-10-13

### Breaking
- `ResourceMetadataProvider` no longer has the public `$metadatas` property or `getMetadatas()`: it keeps each resource's metadata in a `WeakMap` and is reset between requests (see Fixed) ([#449](https://github.com/components-web-app/api-components-bundle/pull/449))

### Fixed
- Memory no longer grows request after request in a worker (FrankenPHP worker mode). `ResourceMetadataProvider` kept every serialised resource and its `_metadata`, and API Platform's skolem IRI converter, which is not tagged `kernel.reset` (api-platform/core#8681), kept every `_metadata` object it gave a `/.well-known/genid/` IRI, each keeping the other's objects alive. Both are now reset between requests. `PropagateUpdatesListener` is reset too, so a flush that fails no longer leaves its entities to be purged and published by the next request's flush, and the user email factories no longer keep the last user they emailed ([#449](https://github.com/components-web-app/api-components-bundle/pull/449))
- A component on a live routed page is readable anonymously when it is also placed on an unrouted page. `ComponentVoter` collected the component's pages with `iterator_to_array()`, which kept the repeated keys of the collections it `yield from`s, so a later page replaced the routed one and the visitor got a 401 ([#450](https://github.com/components-web-app/api-components-bundle/pull/450))

## [2.0.0-alpha.20](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.19...2.0.0-alpha.20) - 2026-10-13

### Added
- `silverback:api-components:warm-http-cache` requests, through the HTTP cache, the API responses server-side rendering fetches for each public route (the route, its `resource_manifest` and every resource the manifest lists, or only the route lookup for a redirect), anonymously and with the module's `Accept`, `preload` and `path` headers and an `Accept-Encoding` of `gzip`, so the cache stores them under the keys SSR asks for. Run it before a new pod takes traffic. Options: `--base-url` (default `http://localhost`), `--path`, `--limit` (shortest paths first), `--concurrency` (default 2), `--max-time`, `--timeout` and `--accept-encoding`. It always exits 0 once it has started, and prints requests, hits, misses, failures and the slowest requests ([#443](https://github.com/components-web-app/api-components-bundle/pull/443))

### Fixed
- The `resource_manifest` of a redirecting route no longer lists its `redirectPath` (a front-end path) among its IRIs, so the module no longer requests it from the API and gets a 404 each time the redirect is rendered. `GET /_/routes/{path}` still returns `redirectPath` ([#445](https://github.com/components-web-app/api-components-bundle/pull/445))

## [2.0.0-alpha.19](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.18...2.0.0-alpha.19) - 2026-10-13

### Breaking
- A page's and a page data's `title` defaults to `null` instead of `'Unnamed Page'`, and page data's `title` column is nullable like the page's. `POST /_/routes/generate` (and `RouteGenerator::create()`) refuses a page or page data with no title, or one that gives no slug, with a 422 and a `title` violation, creating nothing; `RouteGeneratorInterface::generatePath()` returns `null` for it. `CwaFixtureBuilder` leaves an untitled page or page data with no `route:` without a route, and treats untitled page data like `withoutRoute()` page data in an `--append` load. Upgrade step: generate and run a migration (it makes `_acb_abstract_page_data.title` nullable), then clear the old default with `UPDATE _acb_page SET title = NULL WHERE title = 'Unnamed Page';` and `UPDATE _acb_abstract_page_data SET title = NULL WHERE title = 'Unnamed Page';` (with your `table_prefix` if it is not `_acb_`) ([#440](https://github.com/components-web-app/api-components-bundle/pull/440))

### Fixed
- Renaming a route whose path is 254 or 255 characters and whose name is taken (it is still named after its old path, as routes created with `name` = `path` are) no longer fails with a 500 from MySQL or PostgreSQL after the rename was written: the redirect's name is shortened to fit its `-N` suffix in 255 characters, and its path stays the old path. `CwaFixtureBuilder::redirect()` shortens a suffixed derived name the same way ([#438](https://github.com/components-web-app/api-components-bundle/pull/438))
- `CwaFixtureBuilder` saves what a `nested()` closure declares when nothing else in the load is new: a component, or an existing group linked to a component, was persisted but never flushed, so an `--append` load could drop it while its summary reported it created ([#437](https://github.com/components-web-app/api-components-bundle/pull/437))

## [2.0.0-alpha.18](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.17...2.0.0-alpha.18) - 2026-10-13

### Breaking
- `RouteGenerator` takes a `ValidatorInterface` ([#433](https://github.com/components-web-app/api-components-bundle/pull/433))
- A page's `uiComponent` is stored as the full component name, `CwaPage<Name>`: a POST or PATCH sending the short name (`PrimaryPageTemplate`, as the admin's page modals do) stores and returns `CwaPagePrimaryPageTemplate`, so pages written through the API and through `CwaFixtureBuilder` agree and `generate-fixtures` reloads them unchanged. Layouts are unchanged. Upgrade step: run `silverback:api-components:prefix-page-ui-components` once to prefix pages already stored with the short name; it is safe to run again ([#431](https://github.com/components-web-app/api-components-bundle/pull/431))

### Fixed
- `POST /_/routes/generate` is a 422 with a `path` violation, and creates nothing, when the parent's path and the title slug together are longer than 255 characters; `RouteGenerator::create()` throws the same `ValidationException` for fixtures. `PATCH /_/routes/{id}` with `cascadeChildPaths` checks every descendant's new path before writing anything, so a rename that would push one over 255 characters is a 422 naming that descendant instead of a 500 after the route and part of the tree were already moved. A cascade to a path under the route's own path no longer recurses without end when an unrouted child page loops back to it ([#433](https://github.com/components-web-app/api-components-bundle/pull/433))
- A value longer than its `VARCHAR(255)` column (a page's `title` or `metaDescription`, any `reference`, `uiComponent`, route `path`/`name`, component position `pageDataProperty`/`pageDataClass`, site config `key`, form `formType`, collection `resourceIri`, user `username`/`emailAddress`/`newEmailAddress`) is a 422 with a field violation instead of a 500 from MySQL or PostgreSQL ([#430](https://github.com/components-web-app/api-components-bundle/pull/430))
- A `PUT` to a user resource updates only the fields it sends. API Platform's default `standard_put` (on 4.x and 5.x) built a new user from the body, so a `PUT` returned 200 after blanking the password hash and resetting roles, `enabled` and email verification, or failed with 422/500 when it sent no email address. The bundle sets `standard_put: false` on every `Put` of an `AbstractUser` resource ([#429](https://github.com/components-web-app/api-components-bundle/pull/429))
- `CwaFixtureBuilder` creates the groups of components declared inside a `nested()` closure, with their positions, so a scaffold generated from a site with nested pages no longer reloads those pages emptied below their first component ([#428](https://github.com/components-web-app/api-components-bundle/pull/428))

## [2.0.0-alpha.17](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.16...2.0.0-alpha.17) - 2026-10-12

### Fixed
- Storing an imagine variant again replaces its file info, so `_metadata.mediaObjects` reports the variant actually stored after a filter's format, quality or size changes. Variant rows written before this fix stay stale: delete them with `DELETE FROM _acb_imagine_cached_file_metadata WHERE filter <> '';`, then purge the HTTP cache, and each row is read again from its stored variant on the next render ([#421](https://github.com/components-web-app/api-components-bundle/issues/421), [#422](https://github.com/components-web-app/api-components-bundle/pull/422))

## [2.0.0-alpha.16](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.15...2.0.0-alpha.16) - 2026-10-12

### Added
- `imagine:generate --limit=N` and `--max-memory=768M` stop a run cleanly with exit 3, meaning variants are still missing: run it again in a fresh process until it exits 0. `--max-memory` checks the process's resident memory (`VmRSS`), which counts libvips's native allocations that `memory_limit` cannot see, and every run generates at least one variant. The libvips operation cache is switched off for the run ([#418](https://github.com/components-web-app/api-components-bundle/issues/418), [#419](https://github.com/components-web-app/api-components-bundle/pull/419))

## [2.0.0-alpha.15](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.14...2.0.0-alpha.15) - 2026-10-11

### Breaking
- Uploads and imagine variants on Google Cloud Storage and S3 are written with a `Cache-Control`: `public, max-age=31536000, immutable` for originals and `public, max-age=2592000` for variants, configured by `silverback_api_components.uploadable.cache_control.original`/`.imagine` (`null` for none) and per field by `#[UploadableField(cacheControl:, imagineCacheControl:)]` (`false` for none). Files stored earlier keep theirs until updated in the bucket. `UploadableFileManager` takes an `UploadableCacheControl` ([#414](https://github.com/components-web-app/api-components-bundle/issues/414), [#415](https://github.com/components-web-app/api-components-bundle/pull/415))

### Added
- `silverback:api-components:imagine:generate` generates every imagine variant not stored yet, one image at a time, so adding a filter no longer makes visitors' requests generate them, with the field's `imagineCacheControl`: run it as a one-off Job after the deploy, then purge the HTTP cache. `--filter` and `--class` narrow it (an unknown one exits 2), `--dry-run` counts what is missing, `-v` lists each variant; it exits 1 if a variant failed. `ImagineFilterGenerator::filter()` reports whether a filter was resolved, skipped over the memory budget or failed ([#413](https://github.com/components-web-app/api-components-bundle/issues/413), [#416](https://github.com/components-web-app/api-components-bundle/pull/416))

## [2.0.0-alpha.14](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.13...2.0.0-alpha.14) - 2026-10-11

### Breaking
- Imagine variants of an AVIF, HEIC or HEIF original are saved as WebP (`cache/<filter>/photo-1a2b3c4d.webp`) unless the filter set has a `format`, on every driver: vips cannot encode them and other drivers often cannot. Variants an earlier version stored for such originals under `.avif`/`.heic`/`.heif` are no longer used and are generated again as WebP; remove the old files with `bin/console liip:imagine:cache:remove` (or `--filter=<filter>` for each filter used on such images). The bundle replaces `liip_imagine.filter.manager`'s class with `Silverback\ApiComponentsBundle\Imagine\FilterManager` unless the application set its own. `MediaObjectFactory` no longer takes a logger ([#410](https://github.com/components-web-app/api-components-bundle/issues/410), [#411](https://github.com/components-web-app/api-components-bundle/pull/411))

### Fixed
- An imagine filter that fails to generate (a codec the driver lacks, a corrupt image) is skipped and logged at error, and the original is served, instead of a 500 for the resource holding the image and every page manifest containing it. Uploads of such images no longer fail either ([#410](https://github.com/components-web-app/api-components-bundle/issues/410), [#411](https://github.com/components-web-app/api-components-bundle/pull/411))

## [2.0.0-alpha.13](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.12...2.0.0-alpha.13) - 2026-10-10

### Breaking
- Imagine variants of a filter set with a `format` are stored with that format's extension (`cache/<filter>/photo-1a2b3c4d.webp`, not `.png`), so they are served with the right `Content-Type`. Existing variants for those filters are generated again under the new name; clear them with `bin/console liip:imagine:cache:remove --filter=<filter>` for each such filter, as nothing else removes the old files ([#404](https://github.com/components-web-app/api-components-bundle/pull/404))
- `ImagineRemoveEvent::$paths` is always an array (empty for every path), and `FileInfoCacheManager::deleteCaches()` with `null` filters deletes only variant rows, keeping the original's row, as the cache resolver only removes variants ([#406](https://github.com/components-web-app/api-components-bundle/pull/406))

### Added
- `"publishedAt": "now"` on a publishable POST, PUT or PATCH publishes by the server's clock, so a browser whose clock is ahead of the server no longer leaves "Publish now" as a draft scheduled a moment ahead. Only the exact string `now` is resolved; a caller who may not publish still cannot set it, and it is a 422 on `?published=true` like any publication date change ([#408](https://github.com/components-web-app/api-components-bundle/pull/408))

### Fixed
- `liip:imagine:cache:remove --filter=<filter>` and `liip:imagine:cache:remove` no longer fail with a `TypeError` after deleting the files: the file info rows of those filters are deleted for every path, and the originals' rows kept ([#405](https://github.com/components-web-app/api-components-bundle/issues/405), [#406](https://github.com/components-web-app/api-components-bundle/pull/406))
- `CacheManager::remove()` accepts a single path or filter as a string, as liip's signature allows, instead of throwing a `TypeError` ([#403](https://github.com/components-web-app/api-components-bundle/issues/403), [#406](https://github.com/components-web-app/api-components-bundle/pull/406))
- An upload is stored with the extension of its content: a PNG uploaded as `holiday.jpg` is stored as `.png`, and one with no extension gets `.png`. A valid extension (`.jpeg`) is kept, and plain text or an unrecognised type keeps the client's extension ([#404](https://github.com/components-web-app/api-components-bundle/pull/404))
- An imagine variant with no file info row (rows lost, or a bucket shared with another database) reports its real type, size and dimensions instead of `-1` and an empty type: the stored variant is read through `FlysystemCacheResolver` and its row saved ([#404](https://github.com/components-web-app/api-components-bundle/pull/404))

## [2.0.0-alpha.12](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.11...2.0.0-alpha.12) - 2026-10-10

### Breaking
- Upgrade step: the imagine file info table (`_acb_imagine_cached_file_metadata`) gets its `unique_cache_item` index on `(path, filter)` and a `NOT NULL DEFAULT ''` `filter` column. Run `silverback:api-components:deduplicate-file-info` first (gives originals an empty filter and removes duplicate rows; safe to run again), then generate and run a migration ([#399](https://github.com/components-web-app/api-components-bundle/pull/399))

### Changed
- `silverback_api_components.imagine.memory_limit` defaults to `320M` instead of `512M`. With GD, sources over about 23 MP now get no imagine filters (the original is served and a warning logged); set it higher, or use the vips driver, to filter larger images ([#400](https://github.com/components-web-app/api-components-bundle/pull/400))

### Fixed
- The file info table's unique index on path and filter now exists: it was declared where Doctrine ignores it, and originals are stored with an empty filter so the index covers them on every database. Caching file info a concurrent request already saved keeps that row ([#399](https://github.com/components-web-app/api-components-bundle/pull/399))

## [2.0.0-alpha.11](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.10...2.0.0-alpha.11) - 2026-10-10

### Breaking
- `MediaObjectFactory` and `UploadableFileManager` take an `ImagineFilterGenerator` (`$imagineFilterGenerator`) instead of liip's `FilterService`; an application that constructs or decorates them must pass the generator ([#397](https://github.com/components-web-app/api-components-bundle/pull/397))

### Added
- `silverback_api_components.imagine.memory_limit` (default `512M`, `null` to disable): imagine filters are generated with `memory_limit` raised to it and restored afterwards, so an application can run its workers with a lower global `memory_limit` ([#397](https://github.com/components-web-app/api-components-bundle/pull/397))
- `silverback:api-components:purge-http-cache --tag <tag> --path </path>` (both repeatable) purges only those tags through the configured purger, never a full flush: `--path` purges the tag a write to the route at that path purges (`<route import prefix>/_/routes/<path>`), whether or not a route exists there. With Souin that is a surrogate-key purge, which also reaches a CDN that purges by tag. Exits 1 when the purge fails, 2 for a tag containing a space or comma, and 0 with nothing purged when no purger is configured ([#396](https://github.com/components-web-app/api-components-bundle/pull/396))
- Invalid files in the orphaned file report: `invalidFiles` lists each referenced stored file that breaks its uploadable field's current `File`/`Image` constraints (`Default` group, composites such as `When` honoured) with its resource, field, path and violation messages, checked from cached file info or, without a row, from the object without decoding it; report only, never modified or deleted. Upgrade step: new `invalid_files` column on `_acb_orphaned_file_report`; generate and run a migration ([#391](https://github.com/components-web-app/api-components-bundle/pull/391))

### Fixed
- An imagine filter whose source is too large to generate within the memory budget is skipped and logged instead of exhausting PHP's memory, on read and on upload; the response still carries the original. The estimate uses the measured cost of the configured driver (GD, Imagick, vips) ([#397](https://github.com/components-web-app/api-components-bundle/pull/397))
- Reading uploadables no longer saves `NULL` filenames: the uploadable normalizer stopped nulling the file fields on the entity, and caching file info (for a file seen for the first time, or an imagine filter generated on read) inserts only its own row instead of flushing every pending change. A page whose request generated a filter or cached file info lost the images of the components serialised before it ([#393](https://github.com/components-web-app/api-components-bundle/pull/393))

## [2.0.0-alpha.10](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.9...2.0.0-alpha.10) - 2026-10-10

### Changed
- `symfony/mercure` ^0.9 and `symfony/mercure-bundle` ^0.6 are allowed alongside ^0.8 and ^0.5 ([#385](https://github.com/components-web-app/api-components-bundle/pull/385))

## [2.0.0-alpha.9](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.8...2.0.0-alpha.9) - 2026-10-08

### Added
- `isReachableWithoutRoute` on pages and page data (admin-only, default `false`): a page with no route that is flagged is readable as though a live route reached it, so an application can serve it from its own routes (e.g. the module's fetch by IRI) with `routable_security` set. Its components, manifest and ancestors follow, as for a routed page, and its nearest routed ancestor must still be readable. A page with a route ignores the flag. Upgrade step: new `is_reachable_without_route` column on the page and page data tables; generate and run a migration ([#382](https://github.com/components-web-app/api-components-bundle/pull/382))

## [2.0.0-alpha.8](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.7...2.0.0-alpha.8) - 2026-10-04

### Breaking
- `api_platform.use_symfony_listeners` is no longer forced on: the bundle follows API Platform's default (off). An application that needs API Platform's listeners must enable it itself; the bundle works either way ([#369](https://github.com/components-web-app/api-components-bundle/pull/369))
- The bundle's API behaviour runs in state provider and processor decorators instead of `EventPriorities` listeners. Removed: `DenyAccessListener`, `ComponentUsageEventListener`, `RouteEventListener`, `DeletedResourceEventListener`, `UploadableEventListener` and the listeners' request/view methods ([#369](https://github.com/components-web-app/api-components-bundle/pull/369))
- Renamed: `EventListener\Api\UserEventListener` → `Helper\User\UserWriteNotifier` (`postWrite()` → `notify()`, id `silverback.api_components.helper.user.write_notifier`); `EventListener\Api\CollectionApiEventListener` → `Helper\Collection\CollectionPopulator` (`transform()` → `populate()`, id `silverback.api_components.helper.collection.populator`); the draft merge moved from `PublishableEventListener` to `Helper\Publishable\PublishableDraftMerger` (id `silverback.api_components.helper.publishable.draft_merger`) ([#369](https://github.com/components-web-app/api-components-bundle/pull/369))
- Upload and download operations no longer use custom controllers; `UploadStateProvider`/`DownloadStateProvider` run them from the read chain ([#369](https://github.com/components-web-app/api-components-bundle/pull/369))
- Mercure 1.0 protocol only: subscribe grants are URL Patterns in `authorization_details` (`…/:id\?`, and `…/:id\?draft=1` for draft access) and the cookie is `__Secure-mercure_access_token`; `symfony/mercure` ^0.8 and `symfony/mercure-bundle` ^0.5 are required. Upgrade steps: set `protocol_version: '1.0'` and `jwt.claims` `iss`/`sub`/`client_id` on the hub in `mercure.yaml`; in the Caddyfile, move the keys into an `issuer <iss> { publisher { jwt … } subscriber { jwt … } }` block matching `iss`, pin `resource_identifier` to the public hub URL (the tokens' `aud`; publishing through the internal URL is 401 otherwise) and drop `protocol_version_compatibility`; on a plain-HTTP hub URL set a prefix-less `cookie_name` on both sides ([#379](https://github.com/components-web-app/api-components-bundle/pull/379))

### Added
- `GET /_/health/live` (`api_components_health_live`): an anonymous, `private, no-store` liveness check that touches no database, cache or remote service, so it stays 200 through a database outage; use it for the liveness probe and `/_/health` for readiness ([#375](https://github.com/components-web-app/api-components-bundle/pull/375))
- Orphaned file report (admin): `POST /_/orphaned_files/scan`, `GET /_/orphaned_files` and `silverback:api-components:scan-orphaned-files` report stored files under the uploadable fields' filesystems and prefixes that no row references (older than `orphaned_files.minimum_age`, default one hour; imagine cache and `orphaned_files.excluded_paths` excluded) as orphaned when the bundle named them or has file info for them and as unknown otherwise, and rows whose file is missing; `POST /_/orphaned_files/delete` deletes selected orphaned paths or all of them, re-checked against a fresh scan, and never an unknown file. Upgrade step: the report is stored in a new table, `_acb_orphaned_file_report`; generate and run a migration ([#373](https://github.com/components-web-app/api-components-bundle/pull/373))

### Fixed
- Stored files, their imagine variants and `_acb_file_info` rows are deleted whenever Doctrine removes an uploadable entity (group, page and orphan cascades, `POST /_/orphaned_resources/delete`, direct removal), only after the flush succeeds, and never while another row still references the path; a failed file delete is logged, not a 500 ([#372](https://github.com/components-web-app/api-components-bundle/pull/372))
- `GET /me` and `GET /…/{id}/usage` work with `use_symfony_listeners: false`: `/me` keeps the controller of the `Get` it is built from and `UserStateProvider` resolves the token user itself, and the usage operation is named after its key ([#369](https://github.com/components-web-app/api-components-bundle/pull/369))

### Tooling
- `API_PLATFORM_USE_SYMFONY_LISTENERS=0|1` sets the flag in the Behat test app, with a cache directory per value, and CI runs one Behat leg with it on ([#369](https://github.com/components-web-app/api-components-bundle/pull/369))
- `simple-phpunit` runs PHPUnit 13.4 ([#378](https://github.com/components-web-app/api-components-bundle/pull/378))

## [2.0.0-alpha.7](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.6...2.0.0-alpha.7) - 2026-09-26

### Fixed
- `scan-orphaned` (and `clean-orphaned`) no longer fails with a `TypeError` when the notification recipients resolve to null, e.g. from an empty `%env(default::MAILER_EMAIL)%`: null or empty recipients mean no email ([#366](https://github.com/components-web-app/api-components-bundle/pull/366))
- `orphaned_resources.notify.recipients` accepts `Name <address>` as well as a bare address, in a list or a comma-separated string (quote a name containing a comma), so the template's default `MAILER_EMAIL` no longer silently stops the orphan alert ([#363](https://github.com/components-web-app/api-components-bundle/pull/363))

### Tooling
- The Behat suite runs as concurrent shards (`bin/behat-parallel`) with coverage merged into one report, and the test app hashes passwords at bcrypt cost 4: about 9x faster locally ([#360](https://github.com/components-web-app/api-components-bundle/pull/360))
- Infection on a pull request mutates only the lines it changes in `src/`, gated at 80; `main` still runs the full set and is the only run that sends the Stryker badge score ([#362](https://github.com/components-web-app/api-components-bundle/pull/362))

## [2.0.0-alpha.6](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.5...2.0.0-alpha.6) - 2026-09-26

### Breaking
- Upgrade step: the orphaned resource report is now stored in a new table, `_acb_orphaned_resource_report`. Generate and run a migration (`doctrine:migrations:diff`). Reports previously held in `cache.app` are not migrated; `GET /_/orphaned_resources` is 404 until the next scan ([#354](https://github.com/components-web-app/api-components-bundle/pull/354))
- `silverback:api-components:clean-orphaned` no longer deletes anything: it is now an alias of `scan-orphaned`, which only scans. Delete orphans through the API (`DELETE` per IRI, or `POST /_/orphaned_resources/delete`) ([#353](https://github.com/components-web-app/api-components-bundle/pull/353))

### Added
- `silverback:api-components:scan-orphaned` emails `silverback_api_components.orphaned_resources.notify.recipients` when the orphaned resources differ from the last alert, with the counts, what is new since then and a link to the admin page (`notify.admin_page_path`, default `/_cwa/orphaned`, on `user.email_links.default_origin`). `--no-notify` skips it; the HTTP scan never emails ([#354](https://github.com/components-web-app/api-components-bundle/pull/354))
- `POST /_/orphaned_resources/delete` (admin) deletes selected orphans (`iris`) or all of them (`all: true`), re-checked against a fresh scan, and returns what was deleted and what was rejected ([#353](https://github.com/components-web-app/api-components-bundle/pull/353))
- Fixture builder: `PageBuilder::withoutRoute()` keeps a non-template page without a route; `generate-fixtures --namespace` sets the generated class's namespace ([#347](https://github.com/components-web-app/api-components-bundle/pull/347))

### Changed
- The orphaned resource report is stored in the database instead of `cache.app`, so it is shared between pods and survives deploys, and its `generatedAt` has microsecond precision ([#354](https://github.com/components-web-app/api-components-bundle/pull/354))
- `silverback:api-components:scan-orphaned` (alias `clean-orphaned`) runs the same scan as `POST /_/orphaned_resources/scan` synchronously, stores the report `GET /_/orphaned_resources` returns, and prints the counts per kind (IRIs with `-v`) ([#353](https://github.com/components-web-app/api-components-bundle/pull/353))

### Fixed
- The orphan scan reports what is orphaned only through an orphaned parent: the positions in an orphaned group, the components only those positions hold, the groups those components own, to any depth, and cycles nothing live reaches. A resource still reached from a live page, layout, component or page data is not listed, and `POST /_/orphaned_resources/delete` accepts the newly listed IRIs ([#358](https://github.com/components-web-app/api-components-bundle/pull/358))
- An admin's `POST /_/orphaned_resources/scan`, or the refresh after `POST /_/orphaned_resources/delete`, no longer absorbs an orphan change: `scan-orphaned` compares with the orphans at the last alert, kept in the same table, instead of with the last stored report. A failed send is retried on the next run ([#356](https://github.com/components-web-app/api-components-bundle/pull/356))
- A delete leaves nothing for the next orphan scan: a component removed by a cascade takes the groups it owns and its unused draft with it. An explicit `DELETE` of a published component still keeps its draft ([#353](https://github.com/components-web-app/api-components-bundle/pull/353))
- A fixture `redirect()` whose `name:` belongs to a route created in the same load throws even when its path already exists, instead of re-pointing that name at the existing route ([#352](https://github.com/components-web-app/api-components-bundle/pull/352))
- A component held by a page data property typed as a parent class (such as `AbstractComponent`) counts as used, so `clean-orphaned` no longer deletes it; it is public only when the page data is on a live route, and editing it purges and publishes the page data ([#349](https://github.com/components-web-app/api-components-bundle/pull/349))
- The new email address and change password forms and `/verify-email` look the user up through `UserRepositoryInterface::loadUserByIdentifier()` instead of the undeclared `find()`/`findOneBy()` ([#346](https://github.com/components-web-app/api-components-bundle/pull/346))
- A failed user email send returns 503 (or is logged after a write) whether or not a logger is configured, instead of a 500 ([#346](https://github.com/components-web-app/api-components-bundle/pull/346))
- `generate-fixtures` names the class after the `--output` file instead of always `GeneratedScaffold` ([#347](https://github.com/components-web-app/api-components-bundle/pull/347))
- `generate-fixtures` emits `withoutRoute()` for a non-template page with no route, so it no longer gains a route on reload ([#347](https://github.com/components-web-app/api-components-bundle/pull/347))
- A fixture `redirect()` whose derived route name is taken gets a suffixed name instead of failing on the unique constraint ([#347](https://github.com/components-web-app/api-components-bundle/pull/347))
- Two scaffold classes in one `doctrine:fixtures:load` no longer fail on detached entities: each scaffold starts a new builder load and `getRoute()` finds existing routes by name ([#347](https://github.com/components-web-app/api-components-bundle/pull/347))

## [2.0.0-alpha.5](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.4...2.0.0-alpha.5) - 2026-09-25

### Breaking
- `RouteGeneratorInterface` gains `generatePath()`: an application with its own route generator must implement it ([#335](https://github.com/components-web-app/api-components-bundle/pull/335))
- A throttled password reset, email verification or new email confirmation request returns 429 with `Retry-After`, where it returned 200 ([#332](https://github.com/components-web-app/api-components-bundle/pull/332))
- Registration and a new email address request whose email link is refused return 201, where they returned 400 for a user that had been saved ([#327](https://github.com/components-web-app/api-components-bundle/pull/327))

### Added
- Fixture builder: `allow:` on page groups, `liveAt()` on pages and page data, `redirect()` and `afterRoutes()` ([#322](https://github.com/components-web-app/api-components-bundle/pull/322))
- Orphaned resource report: `POST /_/orphaned_resources/scan` and `GET /_/orphaned_resources` (admin) list unowned groups, empty positions and unused components ([#329](https://github.com/components-web-app/api-components-bundle/pull/329))
- `doctrine:fixtures:load --append` with a `CwaFixtureBuilder` scaffold creates only what is missing and prints a created/kept/skipped summary; adds `PageDataBuilder::withoutRoute()` and `RouteGeneratorInterface::generatePath()` ([#335](https://github.com/components-web-app/api-components-bundle/pull/335))

### Fixed
- The current-password check (`UserPasswordValidator`) reloads the user through `UserRepositoryInterface::loadUserByIdentifier()` instead of the undeclared `find()`, so it works with an application's own user repository ([#337](https://github.com/components-web-app/api-components-bundle/pull/337))
- `generate-fixtures` writes a scaffold that loads and gives back the same site: published state and drafts, uploaded files, component-owned and shared groups, relations, dates, inherited and non-public fields, meta descriptions, scheduled routes and redirects. It lists anything it cannot reproduce ([#322](https://github.com/components-web-app/api-components-bundle/pull/322))
- An application's `#[ORM\MappedSuperclass]` between `AbstractComponent` or `AbstractPageData` and its entities no longer breaks queries with a missing table ([#328](https://github.com/components-web-app/api-components-bundle/pull/328))
- A refused email link no longer leaves a half-done change: a password reset request is a 400 that keeps the existing reset token, and an email after a completed user write (welcome, account enabled, email change and the rest) is logged at error instead of turning the saved write into a 400 ([#327](https://github.com/components-web-app/api-components-bundle/pull/327))
- A throttled password reset, email verification or new email confirmation request is a 429 with `Retry-After` instead of a 200 that sends nothing. Each flow has its own throttle: new `user.new_email_confirmation.repeat_ttl_seconds` and `user.email_verification.repeat_ttl_seconds` (default 300), with `password_reset.repeat_ttl_seconds` now governing only password resets. The throttle starts only once the email is sent ([#332](https://github.com/components-web-app/api-components-bundle/pull/332))
- The `UserPassword` constraint no longer fails with an undefined-method error for a signed-in user that is not the bundle's user, such as an in-memory admin ([#334](https://github.com/components-web-app/api-components-bundle/pull/334))

### Tooling
- `CHANGELOG.md` is kept for every change, and pushing a tag publishes its section as the GitHub release notes ([#320](https://github.com/components-web-app/api-components-bundle/pull/320))
- PHPStan: all 23 `method.notFound` baseline entries resolved; the baseline is down from 98 findings to 69 ([#334](https://github.com/components-web-app/api-components-bundle/pull/334))

## [2.0.0-alpha.4](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.3...2.0.0-alpha.4) - 2026-09-24

### Breaking
- User email links use the request origin only when it matches `user.email_links.allowed_origins`, else `email_links.default_origin`; with neither set the emails are not sent (400) ([#316](https://github.com/components-web-app/api-components-bundle/pull/316))

### Added
- `GET /_/health`: uncached readiness check, 200 or 503 ([#315](https://github.com/components-web-app/api-components-bundle/pull/315))

### Fixed
- A failed HTTP cache purge after a write is logged instead of turning the saved write into a 500 ([#314](https://github.com/components-web-app/api-components-bundle/pull/314))

### Tests
- Pin the exact cache tags a Route write purges under the API prefix ([#317](https://github.com/components-web-app/api-components-bundle/pull/317))

## [2.0.0-alpha.3](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.2...2.0.0-alpha.3) - 2026-09-24

### Changed
- The manifest lists a component's own component groups, positions and components ([#310](https://github.com/components-web-app/api-components-bundle/pull/310))

## [2.0.0-alpha.2](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.1...2.0.0-alpha.2) - 2026-09-24

First 2.x release since `2.0.0-alpha.1` in 2020. Requires PHP 8.5, Symfony ^7.4 || ^8.1, API Platform ^4.4 || ^5.0, Doctrine ORM 3.

### Breaking
- Upgrade to API Platform 4; PUT no longer supported by default ([2b2a2531](https://github.com/components-web-app/api-components-bundle/commit/2b2a2531), [1d4e0478](https://github.com/components-web-app/api-components-bundle/commit/1d4e0478))
- Doctrine ORM 3 ([#177](https://github.com/components-web-app/api-components-bundle/pull/177)); ORM mappings moved from XML to attributes ([8b28106b](https://github.com/components-web-app/api-components-bundle/commit/8b28106b))
- PHP 8.5 required ([91b88cf6](https://github.com/components-web-app/api-components-bundle/commit/91b88cf6)); dependency floors raised ([#285](https://github.com/components-web-app/api-components-bundle/pull/285))
- Service IDs renamed to `silverback.api_components.*`, with class-name aliases kept ([59a3837f](https://github.com/components-web-app/api-components-bundle/commit/59a3837f))
- Page hierarchy moved to `parentPage`/`parentPageData` on `AbstractPage`; `nested` and `parentRoute` removed ([51bf3be7](https://github.com/components-web-app/api-components-bundle/commit/51bf3be7))
- Manifest endpoint renamed to `/_/resource_manifest/{id}` and returns a nested tree per depth ([b8ed6a3d](https://github.com/components-web-app/api-components-bundle/commit/b8ed6a3d), [8db3df53](https://github.com/components-web-app/api-components-bundle/commit/8db3df53))
- Filters are API Platform `QueryParameter`s: `?search=` replaces per-field search ([#297](https://github.com/components-web-app/api-components-bundle/pull/297)); `OrSearchFilter` removed ([#303](https://github.com/components-web-app/api-components-bundle/pull/303))
- Uploads stored under tokenised filenames ([79f4365a](https://github.com/components-web-app/api-components-bundle/commit/79f4365a))
- `urlGenerator: 'public'` honours the filesystem's `public_url` config ([#269](https://github.com/components-web-app/api-components-bundle/pull/269))
- A POST form submit is a full submit; PATCH only validates ([#264](https://github.com/components-web-app/api-components-bundle/pull/264), [#280](https://github.com/components-web-app/api-components-bundle/pull/280))
- `user:create` fails on validation violations instead of writing a duplicate ([#274](https://github.com/components-web-app/api-components-bundle/pull/274))
- `refresh-tokens:expire --field` accepts only `username` and `emailAddress` ([#273](https://github.com/components-web-app/api-components-bundle/pull/273))
- Route generation refuses a page whose parent has no route (422) ([#246](https://github.com/components-web-app/api-components-bundle/pull/246))
- A component placed only in unreachable pages is no longer public ([#233](https://github.com/components-web-app/api-components-bundle/pull/233))
- Mercure is a runtime dependency; symfony/mercure 0.8 supported ([#281](https://github.com/components-web-app/api-components-bundle/pull/281))
- `make:rename-component` writes a Doctrine Migrations `Version` file in the configured path ([#275](https://github.com/components-web-app/api-components-bundle/pull/275))

### Added
- Nested sub-pages, route children endpoint and `cascadeChildPaths` ([51bf3be7](https://github.com/components-web-app/api-components-bundle/commit/51bf3be7), [f85cf3d4](https://github.com/components-web-app/api-components-bundle/commit/f85cf3d4))
- `Route.liveAt` scheduled publication, inherited down the page hierarchy ([#229](https://github.com/components-web-app/api-components-bundle/pull/229), [#231](https://github.com/components-web-app/api-components-bundle/pull/231))
- `CwaFixtureBuilder` and `AbstractCwaScaffold` ([f85cf3d4](https://github.com/components-web-app/api-components-bundle/commit/f85cf3d4), [79f1a765](https://github.com/components-web-app/api-components-bundle/commit/79f1a765), [bdf50025](https://github.com/components-web-app/api-components-bundle/commit/bdf50025))
- Makers: `make:api-component`, `make:page-data`, `make:cwa-scaffold`, `make:rename-component` ([942c192c](https://github.com/components-web-app/api-components-bundle/commit/942c192c), [e8312764](https://github.com/components-web-app/api-components-bundle/commit/e8312764), [ecfc8dee](https://github.com/components-web-app/api-components-bundle/commit/ecfc8dee), [f48eec00](https://github.com/components-web-app/api-components-bundle/commit/f48eec00))
- `silverback:api-components:generate-fixtures` command ([f48eec00](https://github.com/components-web-app/api-components-bundle/commit/f48eec00))
- Command to clean orphaned components and groups ([83c63a0f](https://github.com/components-web-app/api-components-bundle/commit/83c63a0f))
- `#[Silverback\ExplicitAllowOnly]` component placement restriction ([dde605ae](https://github.com/components-web-app/api-components-bundle/commit/dde605ae))
- `#[UploadableField(requiredOnPublish: true)]` ([9d56debd](https://github.com/components-web-app/api-components-bundle/commit/9d56debd), [#267](https://github.com/components-web-app/api-components-bundle/pull/267))
- `ComponentPosition.pageDataClass` ([c09c7bb9](https://github.com/components-web-app/api-components-bundle/commit/c09c7bb9))
- Site config parameters resource ([28954d51](https://github.com/components-web-app/api-components-bundle/commit/28954d51))
- Resend verification and new-email confirmation emails ([80d6329f](https://github.com/components-web-app/api-components-bundle/commit/80d6329f))
- Route filtering, ordering and redirect endpoint ([34137f63](https://github.com/components-web-app/api-components-bundle/commit/34137f63), [f95a84ce](https://github.com/components-web-app/api-components-bundle/commit/f95a84ce))
- Data admin ([#172](https://github.com/components-web-app/api-components-bundle/pull/172))
- CWA Symfony profiler panel ([3797fdd5](https://github.com/components-web-app/api-components-bundle/commit/3797fdd5))
- Cache headers: auth-scoped responses are `private, no-store` ([#201](https://github.com/components-web-app/api-components-bundle/pull/201))
- Shared cache lifetime capped at the next scheduled transition ([#240](https://github.com/components-web-app/api-components-bundle/pull/240))
- Manifests tagged per rendering depth, not by every member IRI ([#244](https://github.com/components-web-app/api-components-bundle/pull/244))
- Rendered HTML purged when a site-wide resource changes ([#235](https://github.com/components-web-app/api-components-bundle/pull/235))
- Purge rendered HTML on request: command and `POST /_/rendered_html/purge` ([#247](https://github.com/components-web-app/api-components-bundle/pull/247))
- Flush the whole HTTP cache: command and `POST /_/http_cache/purge` ([#291](https://github.com/components-web-app/api-components-bundle/pull/291))
- The manifest lists a page's layout component groups once ([#307](https://github.com/components-web-app/api-components-bundle/pull/307))
- `dev-main` aliased to `2.x-dev` ([#308](https://github.com/components-web-app/api-components-bundle/pull/308))

### Fixed
- Route and page collections filter on the inherited `liveAt` ([#236](https://github.com/components-web-app/api-components-bundle/pull/236))
- Route publication and reachability resolved by traversal ([#233](https://github.com/components-web-app/api-components-bundle/pull/233))
- `OrSearchFilter` no longer ORs away security predicates ([#238](https://github.com/components-web-app/api-components-bundle/pull/238))
- Mercure subscribe topics include the application's route prefix ([#305](https://github.com/components-web-app/api-components-bundle/pull/305))
- A failed Mercure publish is logged instead of answering a saved write with a 500 ([#284](https://github.com/components-web-app/api-components-bundle/pull/284))
- Uploaded files no longer disappear on publish ([#209](https://github.com/components-web-app/api-components-bundle/pull/209))
- A missing source image skips its imagine filter ([#301](https://github.com/components-web-app/api-components-bundle/pull/301))
- `/resend-verify-email/{username}` is routable ([#217](https://github.com/components-web-app/api-components-bundle/pull/217))
- `createdAt` enforced on write; `user.email_verification` keys all resolve ([#221](https://github.com/components-web-app/api-components-bundle/pull/221))
- Config guards declared but never checked are enforced ([#242](https://github.com/components-web-app/api-components-bundle/pull/242))
- API Platform's default exception statuses kept ([#295](https://github.com/components-web-app/api-components-bundle/pull/295))
- API Platform's Symfony listeners enabled by the bundle ([#282](https://github.com/components-web-app/api-components-bundle/pull/282))
- References to classes removed upstream ([#288](https://github.com/components-web-app/api-components-bundle/pull/288))
- `ComponentPosition` moves no longer leave duplicate `sortValue`s ([#279](https://github.com/components-web-app/api-components-bundle/pull/279))
- Filtered `componentPositions` stay a JSON list ([#300](https://github.com/components-web-app/api-components-bundle/pull/300))
- Unrouted pages passed through in route children and path cascades ([#268](https://github.com/components-web-app/api-components-bundle/pull/268))
- `make:rename-component` table names, escaped JSON and unresolvable IRIs ([#263](https://github.com/components-web-app/api-components-bundle/pull/263), [#265](https://github.com/components-web-app/api-components-bundle/pull/265), [#248](https://github.com/components-web-app/api-components-bundle/pull/248))
- Maker prompts and help text ([#220](https://github.com/components-web-app/api-components-bundle/pull/220), [#262](https://github.com/components-web-app/api-components-bundle/pull/262))
- Orphan-clean progress bar sized by component count ([#261](https://github.com/components-web-app/api-components-bundle/pull/261))
- JWT no longer leaks across requests in worker mode ([ef947ddc](https://github.com/components-web-app/api-components-bundle/commit/ef947ddc))
- Draft components excluded from anonymous manifests ([6a43adee](https://github.com/components-web-app/api-components-bundle/commit/6a43adee))
- POST to Page/PageData requires `routable_security` ([3c749304](https://github.com/components-web-app/api-components-bundle/commit/3c749304))
- Double Mercure publish from a re-entrant flush ([d702566e](https://github.com/components-web-app/api-components-bundle/commit/d702566e))

### Tooling
- PHPStan level 5 in CI, Scrutinizer retired ([#294](https://github.com/components-web-app/api-components-bundle/pull/294), [#292](https://github.com/components-web-app/api-components-bundle/pull/292))
- CI no longer depends on avoidable network downloads ([#239](https://github.com/components-web-app/api-components-bundle/pull/239), [#277](https://github.com/components-web-app/api-components-bundle/pull/277))
- Behat coverage and mutation gates fixed ([#219](https://github.com/components-web-app/api-components-bundle/pull/219), [#203](https://github.com/components-web-app/api-components-bundle/pull/203), [#210](https://github.com/components-web-app/api-components-bundle/pull/210))
- API Platform 4.4 and 5 both supported ([#302](https://github.com/components-web-app/api-components-bundle/pull/302))

Earlier 2020–2024 changes, made before the move to pull requests, are in the [full diff](https://github.com/components-web-app/api-components-bundle/compare/2.0.0-alpha.1...2.0.0-alpha.2). Some notable ones:
- `RouteGenerator::create()` accepts any `RoutableInterface`, and `RouteGeneratorInterface` is added
- `ComponentGroup.location` lets templates choose which group renders where
- `/me` returns roles, including hierarchical ones
- An expired JWT cookie is returned on logout
- Component collection renamed to component group ([cce8a233](https://github.com/components-web-app/api-components-bundle/commit/cce8a233))
