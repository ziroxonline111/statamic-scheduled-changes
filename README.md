# Karelia Scheduled Changes

Scheduled changes for Statamic entries. **[Product page](https://ziroxonline111.github.io/karelia-labs/products/karelia-scheduled-changes/)** · [Documentation](https://ziroxonline111.github.io/karelia-labs/products/karelia-scheduled-changes/docs/) · [Support](https://ziroxonline111.github.io/karelia-labs/products/karelia-scheduled-changes/support/) · [Security](https://ziroxonline111.github.io/karelia-labs/products/karelia-scheduled-changes/security/) · [Privacy](https://ziroxonline111.github.io/karelia-labs/products/karelia-scheduled-changes/privacy/) · [EULA](https://ziroxonline111.github.io/karelia-labs/products/karelia-scheduled-changes/eula/)

Edit a published entry today and choose when the change goes live. The sale price on Friday at 18:00, the holiday opening hours on the 23rd, the new product name on the first of the month. Until then, visitors see the entry as it is. Every upcoming change is listed in one place, where it can be moved to another time or cancelled.

![Content → Scheduled Changes lists every upcoming change, what it changes and when](https://raw.githubusercontent.com/ziroxonline111/statamic-scheduled-changes/main/docs/overview.png)

## Why

Statamic can hold back a new entry until a date, but it cannot hold back a change to an entry that is already published: the moment you save, the change is live. So price changes, opening hours and announcements wait until someone is at the keyboard at the right minute, or go live too early.

## Features

- **Schedule a change to a published entry.** Edit the entry as usual, choose a date and time under *Schedule changes* in the sidebar, and save. The live entry stays as it is until then.
- **Only what you changed.** A change holds the fields you edited in that save, so other edits made to the entry in the meantime stay.
- **Field values, the slug and unpublishing.** Schedule new content, a new slug, or switching the entry off.
- **Several changes per entry.** They go live in time order: a new price on Friday, a new product name on the first of the month.
- **All upcoming changes in one place.** *Content → Scheduled Changes* lists them by time, with each field's value now and after the change, who scheduled it and when.
- **Move or cancel.** Pick a new time for a change, or cancel it and leave the entry as it is.
- **Edited since.** When a field was edited after its change was scheduled, the list says so, before the scheduled value replaces the edit.
- **Goes live through Laravel's scheduler**, checked every minute. If the scheduler is not set up, a due change goes live with the next request to the site, and the list warns that the scheduler is not running.
- **Statamic's permissions decide.** Scheduling, moving and cancelling need permission to edit the entry, and with revisions on, to publish it. They are checked again when the change goes live. The list only shows changes to entries the person may view.
- **Multisite.** Each localization has its own changes, and the list follows each person's site access.
- **Deleted entries** take their scheduled changes with them.
- **Statamic Core or Pro.** Works with revisions off, the default and the only option on Core, and with revisions on.

## Requirements

- Statamic 6.45 or later. **Pro is not needed.**
- PHP 8.3 or later
- Laravel's scheduler running on the server (one cron line, see below). Without it, changes still go live, with the first request after their time.

## Installation

```bash
composer require karelialabs/statamic-scheduled-changes
```

The *Schedule changes* field appears in the sidebar of published entries, and **Scheduled Changes** appears under **Content** in the Control Panel.

## Setting up

Add Laravel's scheduler to your server's crontab, if your site does not run it already:

```
* * * * * cd /path-to-your-site && php artisan schedule:run >> /dev/null 2>&1
```

The addon puts its own task, `scheduled-changes:apply`, on the schedule every minute. `php artisan schedule:list` shows it. You can also run `php artisan scheduled-changes:apply` yourself to put due changes live at once.

As long as the scheduler has not run in the last five minutes, the **Scheduled Changes** page shows a warning with this line, to copy.

## Scheduling a change

1. Open a published entry and make your changes.
2. Under **Schedule changes** in the sidebar, choose a date and time.
3. Save. The form shows the live entry again, and the sidebar lists the change.

Leave the time empty to save as usual: the change goes live at once.

On **Content → Scheduled Changes**, **Move** picks a new time for a change and **Cancel** drops it, leaving the entry as it is.

## What a change holds

- The fields you changed in that save, with the values you gave them. Statamic validates them when you save, as usual, and they are checked against the rules of their fields again when the change goes live.
- What you changed is compared with the live entry. So a change that puts a value back, such as the normal price after a sale, can only be scheduled once the sale price is live.
- When the time comes, each of those fields gets its scheduled value, also if someone edited that field after the change was scheduled. The list marks such fields **Edited since**, so you can move or cancel the change before then. Other fields are left as they are at that time.
- A new slug and switching the entry off can be scheduled too. Moving an entry to another parent in a structured collection cannot; save that on its own.
- Each localization of an entry has its own changes. A change to the origin also reaches the localizations wherever they use the origin's value.
- When a change goes live, the entry shows the person who scheduled it as its last editor. The entry is saved through Statamic in the usual way.

## With revisions on

Revisions are off by default and need Statamic Pro. In a collection that has them on:

- Scheduling and moving a change also need permission to publish entries in that collection.
- Use the button that saves your changes: saving with a time schedules everything in the form that differs from the live entry, your working copy included, and makes no new working copy. **Publish** publishes the working copy at once, as usual.
- When the change goes live, it is added to the entry's revision history as *Scheduled change*.
- A working copy last saved before the change was scheduled went live with it, so it is removed. A working copy saved later keeps its own edits and takes the scheduled values in the fields it left unchanged, so publishing it later does not undo the change.

## Who can schedule

- **Schedule a change, move it or cancel it:** permission to edit the entry, and with revisions on, to publish it. People without it do not get the field.
- **See a change on Content → Scheduled Changes:** permission to view the entry, and on a multisite install access to its site. Changes the person may see but not change are marked *View only*.

Permissions are checked when a change is scheduled, moved or cancelled, and again when it goes live: the person who scheduled it must still be allowed to make it, with the permissions and the revisions setting of that moment. If they are not, or their account was deleted, the change does not go live. It stays on the list marked *Could not be applied*, with the reason, and the entry stays as it is. The scheduler tries it again every minute, so it goes live if the person gets the permission back. Someone who may make the change can also move it to schedule it again, and it then goes live with their permissions and their name. Or cancel it.

## Good to know

- **Only published entries.** A draft does not get the field: keep working on it and publish it when it is ready.
- **Times** are chosen and shown in each person's own time zone, to the minute, and must be in the future. With the scheduler running, a change goes live within a minute of its time.
- **Without the scheduler**, a due change goes live with the next request to the site, on the front end or in the Control Panel, and that request waits for the save. Pages served from full-measure static caching never reach PHP, so on such a site set up the cron line.
- **If a change cannot be saved**, for example because another addon stops the save or a value no longer passes the rules of its field, it stays on the list marked *Could not be applied*, the reason is written to your site's log, and the scheduler tries again every minute until it goes live or you move or cancel it.
- **Changes are stored as files**, one YAML file per change in `storage/statamic/scheduled-changes`. Keep that folder when you deploy, as you keep the rest of `storage`.
- **Nothing changes for visitors before the time**, so your templates, the REST API and GraphQL show the live entry until the change goes live.
- **Not tested:** entries stored in a database instead of files, and Statamic's experimental autosave.
- **Nothing leaves your server.** The addon has no telemetry and never contacts us. It writes to your site's log only when something needs attention, such as a change that cannot be applied or whose entry no longer exists.

## Uninstalling

Run `composer remove karelialabs/statamic-scheduled-changes`. Changes that have not gone live never will. They stay in `storage/statamic/scheduled-changes` until you delete that folder.

## Support

Email **support@karelialabs.com** with your Statamic version and the addon version. Questions and bug reports are welcome.

## Licence

Commercial. A licence from the Statamic Marketplace covers one production site; development and staging copies are free. See [LICENSE.md](LICENSE.md) and the [end user licence agreement](https://ziroxonline111.github.io/karelia-labs/products/karelia-scheduled-changes/eula/).
