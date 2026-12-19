# Changelog

## 1.0.0 (2026-12-19)

First release.

- A *Schedule changes* field in the sidebar of published entries. Saving with a date and time keeps the change until then, and the live entry stays as it is. Saving without a time works as before.
- A change holds the fields edited in that save, including a new slug or unpublishing the entry. Moving an entry to another parent is refused with a message.
- Several changes per entry go live in time order. A field edited after its change was scheduled still gets the scheduled value, and the list marks it *Edited since*.
- *Content → Scheduled Changes* lists upcoming changes with each field's value now and after the change, who scheduled it and when. Changes can be moved to another time or cancelled there.
- Changes go live through Laravel's scheduler every minute, with the `scheduled-changes:apply` command. Without the scheduler, the next request to the site puts a due change live, and the list warns that the scheduler is not running.
- Scheduling, moving and cancelling need permission to edit the entry, and with revisions on, to publish it. The list only shows changes to entries the person may view, and follows site access on multisite installs.
- Each localization has its own changes. A change to the origin reaches localizations wherever they use the origin's value.
- With revisions on, a change that goes live is added to the entry's revision history, and a working copy saved after the change was scheduled keeps its own edits.
- Deleting an entry drops its scheduled changes. A change that cannot be saved stays on the list with the reason, is written to the log, and is tried again every minute.
