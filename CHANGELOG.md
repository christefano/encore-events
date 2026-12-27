# Changelog

## 1.0.0

First release.

### Schedules

- Daily, weekly, biweekly, monthly, bimonthly, and custom patterns. Monthly repeats on a day of the month or on a weekday (like the first Saturday).
- Custom repeats every few days, weeks, or months. It can also use dates that you type in.
- A series ends on a date or after a number of events. "None" is the default pattern, so saving a normal event does nothing.
- A month without the day you picked (like February 31) shows as skipped with the reason.

### Creating events

- "Immediately" creates the whole schedule in batches.
- "WP-Cron" keeps a rolling window of upcoming events (8 weeks by default), with an optional limit on the total.
- A preview shows which dates will be created and which will be skipped (and why).
- New events are Published or Draft. Draft titles get " (DRAFT)" until they're published.
- Ticket definitions are copied. Sale dates move with the event date and stock starts at capacity.

### Holidays

- Skip US federal holidays, Christmas Eve, New Year's Eve, and Easter (optional). Observed dates can be skipped too.
- Add your own excluded dates for one series or the whole site.

### Managing a series

- "Update future recurring events" copies the original's saved content to future events that haven't been edited.
- Editing a recurring event detaches it from its series. You can also detach it yourself.
- The Recurring Events list has search, sorting, status views, and bulk actions (including Cancel and Trash).
- Canceled events use The Events Calendar's "canceled" status, so their pages stay up.
- Trashing the original leaves its recurring events in place.

### Admin

- Settings has the site-wide defaults. Tools has the run log, a "Run now" button, and a holiday calendar.
- Inside Ryō Chess, Tools and Settings are tabs on the Recurring Events page.
