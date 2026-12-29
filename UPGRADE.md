# Upgrading from a 2.0 alpha to the beta

This gathers the steps that most sites need. The [changelog](CHANGELOG.md) has every change, under each version's **Breaking** heading.

Read from the version you are on now, and do the steps of every later version. Update `@cwa/nuxt` in the same deploy.

## Every site

1. Update the package: `composer require "components-web-app/api-components-bundle:^2.0@beta"`
2. Generate a migration with `doctrine:migrations:diff`, read it, and run it before the new code serves requests. One migration covers every version you skip.
3. Deploy, then run `cwa:api:purge-http-cache --all`.

## From before alpha.12

Update to alpha.68 first and run `silverback:api-components:deduplicate-file-info` before its migration. Later versions no longer have that command.

## From before alpha.18

Page components are stored by their full name. Run `cwa:api:prefix-page-ui-components` once after updating.

## From before alpha.46: admin roles

- Most admin checks need `ROLE_CMS_ADMIN`, and user management needs `ROLE_USER_ADMIN`. `ROLE_ADMIN` and `ROLE_SUPER_ADMIN` reach what they need through the role hierarchy, which the bundle adds to.
- Writing content needs the publish permission, whatever your own access rules say.
- Remove any `ROLE_SUPER_ADMIN` check you put on user operations, or user admins stay locked out.

## From before alpha.50

- The bundle no longer installs `nelmio/cors-bundle`. Run `composer require nelmio/cors-bundle` with this update if your site uses it.
- The password reset and resend email addresses accept `POST` only. If your `access_control` requires a login for `POST`, allow these paths before that rule.
- Set `api_platform.graphql.enabled: false` if `webonyx/graphql-php` is installed.
- Most of the bundle's internal classes are `final`. Decorate a service instead of extending its class.
- A custom refresh token storage needs the new `RefreshTokenStorageInterface` methods. They change again in alpha.53 and alpha.66.

## From before alpha.53: sign-in and sessions

- PHP needs the `sodium` extension.
- Everyone signs in again if their session started before alpha.50.
- Admins are signed out after 30 minutes without activity. Change it with `user.idle_timeout`, or in the site settings.
- The change history is on by default. Set `change_history.enabled: false` to leave it out.
- Allow `POST` requests to `/2fa/` without a login in `access_control`.

## From before alpha.54: passwords and two-factor

- Two-factor sign-in is required of every admin and editor account. Change it with `two_factor.required_roles`.
- A new password needs at least 15 characters. Existing passwords still work.
- Changing your own password needs the current one.

## From before alpha.61

Usernames and email addresses are unique in the database, so the migration fails if two users share one. Find duplicates first, and check `email_address` the same way:

```sql
SELECT username, COUNT(*) FROM <user table> GROUP BY username HAVING COUNT(*) > 1;
```

## From before alpha.66

A session ends seven days after signing in, however active it is. Change it with `user.session_max_age_days`.

## From before alpha.69

- `/_/orphaned_resources` is `/_/content_health`, and `/_/orphaned_files` is `/_/uploadable_health`. Their settings are under `health_check`.
- Purging the whole cache needs `--all` on the command, or `{"all": true}` in the request. Without it, nothing is purged.
- `http_cache.warm_after_flush` is `http_cache.warm_after_purge`.

## From before alpha.70: the rename

No old name still works, so change all of these in one deploy.

| Old | New |
|---|---|
| `Silverback\ApiComponentsBundle\` | `Cwa\ApiBundle\` |
| `SilverbackApiComponentsBundle` in `config/bundles.php` | `Cwa\ApiBundle\CwaApiBundle` |
| `use Silverback\ApiComponentsBundle\Annotation as Silverback;` and `#[Silverback\…]` | `use Cwa\ApiBundle\Annotation as Cwa;` and `#[Cwa\…]` |
| `silverback_api_components:` in configuration | `cwa_api:` |
| `@SilverbackApiComponentsBundle/…` in routes | `@CwaApiBundle/…` |
| `@SilverbackApiComponents` in Twig | `@CwaApi` |
| `silverback:api-components:…` commands | `cwa:api:…` |
| `silverback.api_components.…` services and tags | `cwa_api.…` |
| `api_components.filesystem.<alias>` services | `cwa_api.filesystem.<alias>` |

Some service names changed in other ways too. The [alpha.70 notes](CHANGELOG.md) list the ones a site is likely to use.

1. Before deploying, let any queued Messenger messages finish, because they name the old classes.
2. Change every deploy script and scheduled job that runs a command.
3. Update the two columns that store a class name. On PostgreSQL and SQLite:

   ```sql
   UPDATE _acb_change_history_entry SET resource_class = REPLACE(resource_class, 'Silverback\ApiComponentsBundle\', 'Cwa\ApiBundle\') WHERE resource_class LIKE 'Silverback%';
   UPDATE _acb_form SET form_type = REPLACE(form_type, 'Silverback\ApiComponentsBundle\', 'Cwa\ApiBundle\') WHERE form_type LIKE 'Silverback%';
   ```

   On MySQL and MariaDB, double every backslash. Use your own table prefix if it isn't `_acb_`.
4. Clear the application's cache pools.

The Composer package, table names, API paths and route names are unchanged.

## From before alpha.75

An account that may edit drafts but not publish is refused in more cases. The [alpha.75 notes](CHANGELOG.md) list them.

## From before alpha.77: the component bin

A component removed from a page can go in a bin and be restored. Run `cwa:api:purge-bin` on a schedule, or nothing in the bin is ever deleted for good. It removes what has been there longer than `bin.max_age_days`, 30 by default.

Run `cwa:api:purge-idempotency-keys` on a schedule too, daily is enough. It deletes the idempotency keys first used more than a day ago, which no request reads any more.

## From beta.1: collaboration state versions

An editor that stores collaboration states must send `forVersion`, the current version of the component or page data the state was made for, when it creates a state and the first time it updates one stored before this version; until then those saves are a 422 on `forVersion`. `@cwa/nuxt-tiptap` 0.1.0-alpha.14 or later sends it; an earlier version's saves are refused. A site with its own editor updates it before deploying. A draft of a published component now has its own state, so states of drafts start empty.

## From beta.2: a state names its own component

A collaboration state saved for a published component that has a draft is stored on the published component and needs that component's version as `forVersion`, where it used to be stored on the draft. An editor that means the draft names the draft's IRI. `@cwa/nuxt-tiptap` 0.1.0-alpha.14 or later does.

## During the beta

The database structure can still change. Any change that needs more than a generated migration, and any other breaking change, comes with written steps in this file.
