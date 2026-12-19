# Changelog

## 1.0.1 (2026-12-20)

### Security

- A change goes live only if the person who scheduled it may still make it, with the permissions and the revisions setting as they are at that moment. Before, permissions were only checked when the change was scheduled, so it went live even if that person had lost access or their account had been deleted since.
- The values in a change must still pass the rules of their fields when it goes live. Before, a rule added after the change was scheduled did not stop it.
- A change that is held back for either reason does not go live. It stays on the list marked *Could not be applied*, with the reason, so that someone who may make it can schedule it again by moving it, or cancel it.
- When an account is deleted, the person's changes are marked at once, so the list shows them before their time comes.
- Cancelling a change needs the same rights as scheduling and moving it, so with revisions on also permission to publish. Before, permission to edit the entry was enough.
- The Scheduled Changes page no longer sends the site's folder on the server to the browser. The cron line it shows has `/path-to-your-site` in its place, and the reason a change could not be applied is shown without the folder. The site's log keeps the full reason.

### Changed

- Moving a change whose author may no longer make it makes it yours: it goes live with your permissions, and the list shows you as the person who scheduled it.

### Licence and privacy

- The licence agreement (EULA) and the privacy policy are now version 1.1, to describe the changes above. EULA 1.1 applies to this version and later. Read them at https://ziroxonline111.github.io/karelia-labs/products/karelia-scheduled-changes/eula/ and https://ziroxonline111.github.io/karelia-labs/products/karelia-scheduled-changes/privacy/.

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
