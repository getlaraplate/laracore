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

**1. Write down who may do what on the tags.** Step 6 deletes the old permissions, and the grants and the ACLs on
them go with them. These two queries list them; keep the answers:

```sql
SELECT r.name AS role, r.guard_name, p.name AS permission
FROM vend_role_has_permissions rp
JOIN vend_roles r ON r.id = rp.role_id
JOIN vend_permissions p ON p.id = rp.permission_id
WHERE p.name LIKE 'default.cms_tags.%'
ORDER BY r.name, r.guard_name, p.name;

SELECT a.id, r.name AS role, p.guard_name, p.name AS permission, a.filters
FROM core_acls a
JOIN vend_permissions p ON p.id = a.permission_id
LEFT JOIN vend_roles r ON r.id = a.role_id
WHERE p.name LIKE 'default.cms_tags.%';
```

If you changed one of the three settings named above for `cms_tags`, write down its value too.

**2. Search your own code and configuration.**

```bash
grep -rnE 'cms_tag(s|gables)|cms[/:.]tag|CMSTables::Tag|CMS\\+(Models\\+(Tag|Pivot\\+Taggable|Translations\\+TagTranslation)|Contracts\\+Taggable|Helpers\\+HasTags|Services\\+TagType|Database\\+Factories\\+TagFactory|Filament\\+Resources\\+Tags|Http\\+Controllers\\+TagTypes)' app config database routes resources
```

Add the directories of your own modules, and search the clients of your API too. What to write instead:

| Found | Write |
|---|---|
| a class of the table in [Old class names](#old-class-names) | the class of Core. The old name still loads, so this can wait |
| `CMSTables::Tags`, `CMSTables::TagsTranslations`, `CMSTables::Taggables` | the same cases of `Laraplate\Core\Enums\CoreTables`. The old ones are gone |
| `Laraplate\CMS\Database\Factories\TagFactory`, the `Tags` resource of the CMS, `TagTypesController` | the ones under `Laraplate\Core`. The old names are gone |
| `Tag::contents()`, or any use of `contents` starting from a tag | start from the content: `Content::query()->whereHas('tags', ...)` |
| the language keys `cms.fields.no_type` and `cms.help.tagPosition` | `app.fields.no_type` and `app.help.tagPosition` |
| a policy or an event listener bound to the old class name as a string | the class of Core: Eloquent and the gate use the real name |

**3. Look for `contents` in what asks for tags.** A tag no longer knows the contents that carry it:

- a request on tags with `relations[]=contents`, or with a filter on `contents`, is refused with `400` or
  `422`. Ask for the contents and filter them by `tags`, or use `GET /api/v1/select/cms/tags/{value}/contents`;
- an ACL on tags whose filter names `contents` lets nobody read. Rewrite it on the columns of the tag when you
  create it again in step 6.

**4. Look for tags named by their id.** The tags get new ids, so an ACL on the contents that filters on `tags.id`, a
search saved by a client, or a pending change of a content that sets its tags holds ids that mean nothing after the
upgrade. Decide the pending changes before you start, and write such an ACL again with the new ids after step 8.

**5. Tell the clients that write.** `insert`, `update`, `delete` and every other write on `cms/tags` answer `403`.
The same call on `core/tags` works.

## The upgrade, step by step

1. **Back up the database.** No step deletes a tag, but step 6 deletes permissions.

2. **Turn maintenance mode on and stop the workers.** `php artisan down`, let the queues drain, then stop the workers
   and Horizon. *If you skip it:* a tag created between step 4 and step 5 takes an id of an old tag, see step 5.

3. **Deploy Core and the CMS together, then clear every cache.**

   ```bash
   composer update getlaraplate/laracore getlaraplate/laracms --with-dependencies
   php artisan optimize:clear
   ```

   *If you update only the CMS,* the application does not start: it names classes the old Core does not have. *If you
   update only Core,* the backoffice shows two pages of tags, and the contents keep using the old one.

   *If you run only `cache:clear`,* the cached routes and the cached components of Filament still name classes of the
   CMS that are gone, and a tag kept in the application cache comes back pointing at the old table. `optimize:clear`
   clears all of them.

   *Check:* `php artisan route:list --path=core/tags` lists the page of Core, and `--path=cms/tags` no page of the
   backoffice.

4. **Run the migrations.** `php artisan migrate --force`. They create the three `core_*` tables, empty. The old
   tables are not touched. `migrate:status` no longer shows the three old migrations, because their files are gone;
   their rows in the `migrations` table do no harm.

   *Check:* `SELECT COUNT(*) FROM core_tags;` answers `0`, and `cms_tags` holds as many rows as before.

5. **Start the new ids after the old ones, before any tag is created.** The new table counts from 1 again, while the
   history of the contents and the import origins still hold the old ids.

   *If you skip it:* the first new tags take the ids of old ones. A content brought back to an old revision in `link`
   mode then gets a tag it never had, without an error, and the import origin of an old tag points at a new, different
   one. With the ids kept apart the first is refused, because the tag does not exist, and the second finds nothing.

   PostgreSQL:

   ```sql
   SELECT setval(
       pg_get_serial_sequence('core_tags', 'id'),
       pg_sequence_last_value(pg_get_serial_sequence('cms_tags', 'id')::regclass)
   );
   ```

   SQLite:

   ```sql
   DELETE FROM sqlite_sequence WHERE name = 'core_tags';
   INSERT INTO sqlite_sequence (name, seq)
   SELECT 'core_tags', seq FROM sqlite_sequence WHERE name = 'cms_tags';
   ```

   MySQL and MariaDB (**not tried**; try it on a copy first). Read the `AUTO_INCREMENT` that the first statement
   shows, and write it in the second:

   ```sql
   SHOW CREATE TABLE cms_tags;
   ALTER TABLE core_tags AUTO_INCREMENT = <that number>;
   ```

   On the other engines, make the identity of `core_tags.id` start after the highest id `cms_tags` ever gave. No
   statement for them was tried.

   If the CMS never had a tag, there is nothing to do: the PostgreSQL statement answers `NULL` and the SQLite one
   inserts no row.

   *Check:* on PostgreSQL the statement answers the last id of `cms_tags`; on SQLite
   `SELECT * FROM sqlite_sequence WHERE name IN ('cms_tags', 'core_tags');` shows the same number twice.

6. **Create the new permissions, then give them.**

   ```bash
   php artisan permission:refresh
   php artisan db:seed --force --class='Laraplate\Core\Database\Seeders\CoreDatabaseSeeder'
   php artisan db:seed --force --class='Laraplate\CMS\Database\Seeders\CMSDatabaseSeeder'
   ```

   - `permission:refresh` creates `default.core_tags.*` for both guards and deletes `default.cms_tags.*`, with the
     grants and the ACLs on them. *If you skip it,* the tag addresses answer `403` to everybody but a superadmin,
     while code that reads or writes a tag directly is not checked at all, because the models let pass a permission
     that does not exist.
   - The seeder of Core adds the settings of `core_tags`. *If you skip it,* the tags get **no version history**: the
     history of a table is on only when its setting exists.
   - The seeder of the CMS gives `select` on the tags back to the default roles: `admin` and `publisher` of `web`,
     `guest` of `api`. *If you skip it,* the content form and the public site read no tags.

   Neither seeder touches the rest, so do it by hand, from the answers you kept:

   - the `system` role, which holds every permission of a new installation. The code that runs as that user, in a
     queue for instance, needs it:

     ```bash
     php artisan tinker --execute '$role = Laraplate\Core\Models\Role::query()->where("name", config("permission.roles.system"))->where("guard_name", "web")->sole(); $role->permissions()->syncWithoutDetaching(Laraplate\Core\Models\Permission::query()->where("guard_name", "web")->where("name", "like", "default.core_tags.%")->pluck("id"));'
     php artisan permission:cache-reset
     ```

   - your own roles and your own ACLs, in the backoffice. In an ACL write `core_tags.` where the filter said
     `cms_tags.`;
   - the settings you had changed.

   *Check:* run the first query of *Before you start* with `default.core_tags.%`, and compare.

7. **Move the clients** that write tags, read `cms/tag-types`, or keep a graph node id, as the first table says.

8. **Give the tags back to the records.** With an importer, run an import that writes **every** content. An
   ordinary run skips a content that did not change at the source, and that content stays without tags:

   ```bash
   php artisan cms:import <importer> --arg update=all
   ```

   `--arg force=1` and `CMS_IMPORT_SKIP_EXISTING=false` mean the same. This writes the imported contents again, and
   **the changes made to them by hand here are lost**: see `Modules/CMS/docs/IMPORTS.md`. An import creates the tags
   again, with new import origins.

   Without an importer, tag the records again by hand or with a script of your own that reads the old tables.

   *Check:* `SELECT COUNT(*) FROM core_taggables;` against the count of `cms_taggables`.

9. **Rebuild the search index of the contents**, when the tags are back:

   ```bash
   php artisan scout:reindex 'Laraplate\CMS\Models\Content'
   ```

   The command queues the work, so it needs a worker. *If you skip it,* a search keeps finding the old tag names and
   the filters on `tags.id` keep the old ids, until each content is saved.

10. **Start the workers and Horizon, and turn maintenance mode off** (`php artisan up`). If you cache the
    configuration and the routes in production (`php artisan optimize`), do it now.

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

Before step 6 the old release works again as soon as its code is back: its tables were not touched. After step 6 run
`permission:refresh` with the old code, and give the grants and the ACLs again from the answers you kept. The tags
created in the meantime stay in the `core_*` tables, which the old release does not read.
