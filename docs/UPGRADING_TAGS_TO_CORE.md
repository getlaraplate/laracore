# Upgrading: the tags move from the CMS to Core

The tag model, its tables, its permissions, its backoffice page and its API address belong to Core. The CMS keeps
using them, together with any other module that has a model with tags. This page is for an installation that already
has tags in the CMS. A new installation needs none of it.

How tags work is in `Modules/Core/docs/rag/MODULE.md`, *Tags*.

## What changes, in short

| Before | After |
|---|---|
| tables `cms_tags`, `cms_tags_translations`, `cms_taggables` | `core_tags`, `core_tags_translations`, `core_taggables` |
| permissions `default.cms_tags.*` | `default.core_tags.*` |
| writes on `cms/tags` | writes on `core/tags`; `cms/tags` only reads, and lists the tags the CMS uses |
| `GET /app/cms/tag-types` | `GET /app/core/tag-types`; the old address answers for one major version |
| backoffice page `/admin/cms/tags` | `/admin/core/tags`, in the Core group |
| settings `versioning.strategy.cms_tags`, `soft_deletes.enabled.cms_tags`, `translations.auto.cms_tags` | the same names with `core_tags` |
| graph node ids `cms:tags:ID` | `core:tags:ID` |
| classes under `Laraplate\CMS` | the same classes under `Laraplate\Core`, see [Old class names](#old-class-names) |

**The existing tags are not copied.** The old tables stay in the database with their rows, and nothing reads them.
After the upgrade every content, category, location and contributor has no tags until they are given again, by an
import (step 8) or by hand.

## Before you start

**1. Write down who may do what on the tags.** Step 6 deletes the old permissions and everything that hangs on them.
Nothing brings it back but these four answers, so keep them in a file.

The permissions of the roles:

```sql
SELECT r.name AS role, r.guard_name, p.name AS permission
FROM vend_role_has_permissions rp
JOIN vend_roles r ON r.id = rp.role_id
JOIN vend_permissions p ON p.id = rp.permission_id
WHERE p.name LIKE 'default.cms_tags.%'
ORDER BY r.name, r.guard_name, p.name;
```

The permissions given straight to a user, without a role:

```sql
SELECT mp.model_type, mp.model_id, p.guard_name, p.name AS permission
FROM vend_model_has_permissions mp
JOIN vend_permissions p ON p.id = mp.permission_id
WHERE p.name LIKE 'default.cms_tags.%'
ORDER BY mp.model_type, mp.model_id, p.guard_name, p.name;
```

The ACLs, which limit the tags a role reads. A `role` that is empty means every role:

```sql
SELECT p.guard_name, p.name AS permission, r.name AS role, a.is_active, a.unrestricted, a.priority,
       a.filters, a.sort, a.description, a.deleted_at
FROM core_acls a
JOIN vend_permissions p ON p.id = a.permission_id
LEFT JOIN vend_roles r ON r.id = a.role_id
WHERE p.name LIKE 'default.cms_tags.%'
ORDER BY p.guard_name, p.name, r.name, a.priority;
```

The API tokens. A token holds the names of the permissions it may use, and an old name opens nothing afterwards:

```sql
SELECT id, name, tokenable_type, tokenable_id, abilities
FROM personal_access_tokens
WHERE abilities LIKE '%default.cms_tags.%'
ORDER BY id;
```

If you changed one of the three settings named above for `cms_tags`, write down its value too.

**2. Search your own code and configuration.**

```bash
grep -rnE 'cms_tag(s|gables)|cms[/:.]tag|CMSTables::Tag|CMS\\+(Models\\+(Tag|Pivot\\+Taggable|Translations\\+TagTranslation)|Contracts\\+Taggable|Helpers\\+HasTags|Services\\+TagType|Database\\+Factories\\+TagFactory|Filament\\+Resources\\+Tags|Http\\+Controllers\\+TagTypes)|cms\.(fields\.no_type|help\.tagPosition|entities\.tags)' app config database routes resources
```

Add the directories of your own modules, and search the clients of your API too. What to write instead:

| In your code | Write |
|---|---|
| a class of the table in [Old class names](#old-class-names) | the class of Core. The old name still loads, so this can wait |
| `CMSTables::Tags`, `CMSTables::TagsTranslations`, `CMSTables::Taggables` | the same cases of `Laraplate\Core\Enums\CoreTables`. The old ones are gone |
| `Laraplate\CMS\Database\Factories\TagFactory`, the `Tags` resource of the CMS, `TagTypesController` | the ones under `Laraplate\Core`. The old names are gone |
| `Tag::contents()`, or any use of `contents` starting from a tag | start from the content: `Content::query()->whereHas('tags', ...)` |
| the language keys `cms.fields.no_type`, `cms.help.tagPosition` and `cms.entities.tags` | the same keys with `app.` in place of `cms.` |
| a policy or an event listener bound to the old class name as a string | the class of Core: Eloquent and the gate use the real name |

If your application has a model called `Tag` of its own, a lookup of `tags` that names no module finds two models and
is refused as ambiguous. Name the module: `app/tags` is yours, `core/tags` is Core's.

**3. Look for `contents` in what asks for tags.** A tag no longer knows the contents that carry it. The search above
does not find these, because `contents` is a common word. Search for it apart, and read the lines it finds:

```bash
grep -rniE 'tags?\b.*\bcontents\b' app config database routes resources
```

A chain of calls written over several lines escapes it, so look also where your code loads tags. What changes:

- a request on tags with `relations[]=contents`, or with a filter on `contents`, is refused with `400` or
  `422`. Ask for the contents and filter them by `tags`, or use `GET /api/v1/select/cms/tags/{value}/contents`;
- an ACL on tags whose filter names `contents` lets nobody read. Rewrite it on the columns of the tag when you
  create it again in step 6.

**4. Look for tags named by their id.** The tags get new ids, so an ACL on the contents that filters on `tags.id`, a
search saved by a client, or a pending change of a content that sets its tags holds ids that mean nothing after the
upgrade. Decide the pending changes before you start, and write such an ACL again with the new ids after step 8. An
ACL on the contents whose filter names `cms_tags.` must name `core_tags.` instead: change it in step 6, or the list
of contents answers `400` to its role.

**5. Tell the clients that write.** `insert`, `update`, `delete` and every other write on `cms/tags` answer `403`.
The same call on `core/tags` works.

## The upgrade, step by step

1. **Close the site, empty the queues, stop the workers.** Choose a long word that nobody can guess: with it you, and
   nobody else, can use the backoffice while the site is closed. Step 6 needs that.

   ```bash
   php artisan down --secret='<your word>'
   ```

   From now on the workers and Horizon take no job, so the queues do not empty by themselves. A worker with `--force`
   does it. Run this for every connection you use; `<queues>` is the list that `php artisan laraplate:queues` prints,
   plus those only you know:

   ```bash
   php artisan queue:work <connection> --queue='<queues>' --force --stop-when-empty
   ```

   *Check:* `php artisan queue:monitor <connection>:<queue>,<connection>:<queue>` shows size 0 for each queue. Do not
   skip this check: the worker says `Queue empty` also when a queue name is wrong. A job that failed waits up to some
   minutes before it is tried again, so run the worker again until the size is 0. A job you leave behind is not lost:
   it runs with the new code after step 10.

   Then stop the workers and Horizon (`php artisan horizon:terminate`), and the program that would start them again.

   *If you skip it:* a tag created between step 4 and step 5 takes an id of an old tag, see step 5, and a worker that
   is still running goes on with the old code.

2. **Back up the database.** Not earlier: what is written before the site is closed would not be in it. No step
   deletes a tag, but step 6 deletes permissions. If somebody may have changed a role, an ACL or a token since, take
   the four answers of *Before you start* again.

3. **Deploy Core and the CMS together, then clear every cache.**

   *Before you run it:* `optimize:clear` can **open the site again without a word**. The flag that keeps it closed is
   in the cache when `APP_MAINTENANCE_DRIVER` is `cache`, or is not set, and clearing the cache deletes it. The third
   command closes the site again. If it was still closed, it does no harm.

   ```bash
   composer update getlaraplate/laracore getlaraplate/laracms --with-dependencies
   php artisan optimize:clear
   php artisan down --secret='<your word>'
   ```

   *If you update only the CMS,* the application does not start: it names classes the old Core does not have. *If you
   update only Core,* the backoffice shows two pages of tags, and the contents keep using the old one.

   *If you run only `cache:clear`,* the cached routes and the cached components of Filament still name classes of the
   CMS that are gone, and a tag kept in the application cache comes back pointing at the old table. `optimize:clear`
   clears all of them.

   *Check:* `php artisan route:list --path=core/tags` lists the page of Core, and `--path=cms/tags` no page of the
   backoffice. `php artisan about --only=environment` says `Maintenance Mode … ENABLED`.

4. **Run the migrations.** `php artisan migrate --force`. They create the three `core_*` tables, empty. The old
   tables are not touched. `migrate:status` no longer shows the three old migrations, because their files are gone;
   their rows in the `migrations` table do no harm.

   *Check:* `SELECT COUNT(*) FROM core_tags;` answers `0`, and `cms_tags` holds as many rows as before.

5. **Start the new ids after the old ones, before any tag is created.** The new table counts from 1 again, while the
   history of the contents and the import origins still hold the old ids.

   *If you skip it:* the first new tags take the ids of old ones. A content brought back to an old revision in `link`
   mode then gets a tag it never had, without an error, and the import origin of an old tag points at a new, different
   one. With the ids kept apart the first is refused, because the tag does not exist, and the second finds nothing.

   The statements below can be run again, also when new tags exist: they never move the counter back. A counter moved
   back gives ids that are taken, and creating a tag then fails.

   PostgreSQL:

   ```sql
   SELECT setval(pg_get_serial_sequence('core_tags', 'id'), GREATEST(
       pg_sequence_last_value(pg_get_serial_sequence('cms_tags', 'id')::regclass),
       pg_sequence_last_value(pg_get_serial_sequence('core_tags', 'id')::regclass),
       (SELECT MAX(id) FROM core_tags)
   ));
   ```

   SQLite, both statements:

   ```sql
   UPDATE sqlite_sequence
   SET seq = MAX(seq, COALESCE((SELECT old.seq FROM sqlite_sequence old WHERE old.name = 'cms_tags'), 0))
   WHERE name = 'core_tags';

   INSERT INTO sqlite_sequence (name, seq)
   SELECT 'core_tags', old.seq FROM sqlite_sequence old
   WHERE old.name = 'cms_tags'
     AND NOT EXISTS (SELECT 1 FROM sqlite_sequence new WHERE new.name = 'core_tags');
   ```

   MySQL and MariaDB (**not tried**; try it on a copy first). Read the `AUTO_INCREMENT` that the first two statements
   show. Only if the number of `cms_tags` is the higher one, write it in the third:

   ```sql
   SHOW CREATE TABLE cms_tags;
   SHOW CREATE TABLE core_tags;
   ALTER TABLE core_tags AUTO_INCREMENT = <the number of cms_tags>;
   ```

   On the other engines, make the identity of `core_tags.id` start after the highest id `cms_tags` ever gave, and
   never below the highest id `core_tags` already has. No statement for them was tried.

   If the CMS never had a tag, there is nothing to do, and the statements change nothing.

   *Check:* on PostgreSQL the statement answers the last id `cms_tags` gave; on SQLite
   `SELECT * FROM sqlite_sequence WHERE name IN ('cms_tags', 'core_tags');` shows the same number twice. The number of
   `core_tags` is higher when new tags exist already.

6. **Create the new permissions, then give them.**

   *Before you run it:*

   - The first command deletes `default.cms_tags.*`, with the grants, the permissions of single users and the ACLs on
     them. Have the four answers of *Before you start* at hand.
   - From the third command on, `admin`, `publisher` and the anonymous `guest` of the API read **every** tag again,
     without the limits your ACLs put on them. Create the ACLs again before step 10 opens the site.
   - The two seeders put back what a new installation has, **not only the tags**. If you took one of these away on
     purpose, take it away again before step 10:
     - `guest` of the API gets `select` on all the public tables of the CMS, comments and contributors included;
     - `admin` gets `select` on every table, and every permission but `lock` on contents, comments, categories and
       presets;
     - default roles, users, settings and scheduled jobs that are missing are made again, the user `superadmin`
       included, with a new password that the command prints.

     To see what changed in the roles, run the first query of *Before you start* without its `WHERE` line, before and
     after.

   ```bash
   php artisan permission:refresh
   php artisan db:seed --force --class='Laraplate\Core\Database\Seeders\CoreDatabaseSeeder'
   php artisan db:seed --force --class='Laraplate\CMS\Database\Seeders\CMSDatabaseSeeder'
   ```

   What each one is for:

   - `permission:refresh` creates `default.core_tags.*` for both guards. *If you skip it,* the tag addresses answer
     `403` to everybody but a superadmin, while code that reads or writes a tag directly is not checked at all,
     because the models let pass a permission that does not exist.
   - The seeder of Core adds the settings of `core_tags`. *If you skip it,* the tags get **no version history**: the
     history of a table is on only when its setting exists.
   - The seeder of the CMS gives `select` on the tags back to the default roles: `admin` and `publisher` of `web`,
     `guest` of `api`. *If you skip it,* the content form and the public site read no tags.

   The rest is by hand, from the answers you kept. To use the backoffice, open `https://<your site>/<your word>` once:
   the browser may then enter the closed site.

   - **The `system` role.** It holds every permission of a new installation, and the code that runs as that user, in a
     queue for instance, needs it. No seeder gives it back:

     ```bash
     php artisan tinker --execute '$role = Laraplate\Core\Models\Role::query()->where("name", config("permission.roles.system"))->where("guard_name", "web")->sole(); $role->permissions()->syncWithoutDetaching(Laraplate\Core\Models\Permission::query()->where("guard_name", "web")->where("name", "like", "default.core_tags.%")->pluck("id"));'
     php artisan permission:cache-reset
     ```

   - **Your own roles,** in the backoffice.
   - **The ACLs,** in the backoffice, every column of the answer. Write `core_tags.` where the filter said
     `cms_tags.`. An ACL that is not active, or has a `deleted_at`, limited nobody: leave it out, or create it not
     active. *If you forget one,* its role reads tags it must not see, without an error.
   - **The permissions of single users.** The backoffice has no page for them. For each line of the answer:

     ```bash
     php artisan tinker --execute 'user_class()::query()->findOrFail(<model_id>)->givePermissionTo(Laraplate\Core\Models\Permission::findByName("<permission>", "<guard_name>"));'
     ```

     with `default.core_tags.` in the name of the permission.
   - **The API tokens.** This writes the new names in the tokens. The tokens themselves stay the same, so the clients
     change nothing. *If you skip it,* they get `403` on the tags:

     ```sql
     UPDATE personal_access_tokens
     SET abilities = REPLACE(abilities, 'default.cms_tags.', 'default.core_tags.')
     WHERE abilities LIKE '%default.cms_tags.%';
     ```

   - **The settings** you had changed.

   *Check:* run the four queries of *Before you start* again with `core_tags` in place of `cms_tags`, and compare them
   with the answers you kept, line by line. Only the names of the tables may differ, and the ACLs you left out.

7. **Move the clients** that write tags, read `cms/tag-types`, or keep a graph node id, as the first table says.

8. **Give the tags back to the records.** There are two ways.

   **With an importer,** run an import that writes **every** content. An ordinary run skips a content that did not
   change at the source, and that content stays without tags.

   *Before you run it:*

   - It writes the imported contents again, and **the changes made to them by hand here are lost**: see
     `Modules/CMS/docs/IMPORTS.md`.
   - The importer must read the argument `update`. Not every one does: some skip every record they already know,
     whatever you ask, and then the contents stay without tags. Ask its own documentation, and if it does not read it,
     use the second way.

   ```bash
   php artisan cms:import --importer='<class of the importer>' --arg='update=all'
   ```

   Add `--bootstrap='<path>/vendor/autoload.php'` when the importer is outside the application, and every `--arg` it
   needs in an ordinary run. `--arg='force=1'` and `CMS_IMPORT_SKIP_EXISTING=false` mean the same as `update=all`. An
   import creates the tags again, with new import origins.

   **Without an importer,** tag the records again by hand, or with a script of your own that reads the old tables.

   *Check:* `SELECT COUNT(*) FROM core_taggables;` against the count of `cms_taggables`.

9. **Rebuild the search index of the contents**, when the tags are back:

   ```bash
   php artisan scout:reindex 'Laraplate\CMS\Models\Content'
   ```

   The command queues the work, so it needs a worker. *If you skip it,* a search keeps finding the old tag names and
   the filters on `tags.id` keep the old ids, until each content is saved.

10. **Start the workers and Horizon, and open the site** (`php artisan up`). If you cache the configuration and the
    routes in production (`php artisan optimize`), do it now.

    *Check:* when the queues are empty, `php artisan queue:failed` lists no new `ReindexSearchJob`.

## What stays lost

- **The history before the upgrade does not bring tags back.** A revision older than the upgrade cannot be restored
  as a whole: the revert is refused, because the schema of the content changed. In `link` mode it is refused for the
  tags that no longer exist, or skips them with `force`.
- **The history of the tags themselves** stays in `core_versions` under the old class name, and no page shows it.
- **The import origins of the old tags** stay in `core_record_origins` and find nothing.

## Old class names

These names of the CMS load the classes of Core for one major version. They are the same class, so type declarations,
`instanceof` and the container accept both:

| Old name | Class |
|---|---|
| `Laraplate\CMS\Models\Tag` | `Laraplate\Core\Models\Tag` |
| `Laraplate\CMS\Models\Translations\TagTranslation` | `Laraplate\Core\Models\Translations\TagTranslation` |
| `Laraplate\CMS\Models\Pivot\Taggable` | `Laraplate\Core\Models\Pivot\Taggable` |
| `Laraplate\CMS\Contracts\Taggable` | `Laraplate\Core\Contracts\Taggable` |
| `Laraplate\CMS\Helpers\HasTags` | `Laraplate\Core\Helpers\HasTags` |
| `Laraplate\CMS\Services\TagTypeRegistry` | `Laraplate\Core\Services\TagTypeRegistry` |
| `Laraplate\CMS\Services\TagTypeDefinition` | `Laraplate\Core\Services\TagTypeDefinition` |

`::class` on an old name gives the old string, while `get_class()` and `getMorphClass()` give the new one, so do not
compare them as text. The names go away in the next major version of the CMS, with the old address of the tag types.

The old names exist only while the application runs: static analysis and IDEs do not know them, and report them as
missing classes. Write the names of Core there.

## Dropping the old tables (optional)

Nothing needs them. Keep them until the tags are back and you have compared the counts of step 8: with the backup they
are the only copy of the old tags. Then drop them in this order, because two of them point at the third:

```sql
DROP TABLE cms_taggables;
DROP TABLE cms_tags_translations;
DROP TABLE cms_tags;
```

The settings of the old tables, `versioning.strategy.cms_tags` and the like, can be deleted too: nothing reads them.

## Going back

Close the site and empty the queues first, as in step 1. The tags created since the upgrade stay in the `core_*`
tables, which the older releases do not read. If you dropped the old tables, put them back from the backup first: the
older releases need them.

**To the last release that had the tags in the CMS.** Put its code back, then clear the caches, which name classes of
this release, and close the site again (see step 3 for the reason):

```bash
php artisan optimize:clear
php artisan down --secret='<your word>'
```

Before step 6 that is all: the old tables were not touched. After step 6, run `permission:refresh` with the old code
and give the grants, the permissions of single users, the ACLs and the names in the API tokens again, from the answers
you kept, this time with `cms_tags` as they were. Then open the site (`php artisan up`) and start the workers.

**Further back, to a release whose classes are under `Modules\`.** Do not go there directly. That way back needs the
class names in `cms_taggables` written the old way, and this release no longer does it: the older code would find **no
tags on any record, without an error**. Go back to the last release that had the tags in the CMS, as above, and from
there follow *Rollback* in `UPGRADING_TO_LARAPLATE_NAMESPACE.md`.
