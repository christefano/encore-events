# Encore Events

*Encore Events* is a WordPress plugin that adds recurring events to free [The Events Calendar](https://wordpress.org/plugins/the-events-calendar/) plugin. It handles daily, weekly, biweekly, monthly, bimonthly, and custom schedules. You can skip US holidays and holiday weekends (when the holiday falls on a Friday or a Monday). [WP-Cron](https://developer.wordpress.org/plugins/cron/understanding-wp-cron-scheduling/) or [WP-Crontrol](https://wordpress.org/plugins/wp-crontrol/) can keep creating new events on their own.

Requires the free The Events Calendar (TEC) plugin, WordPress 6.7+, and PHP 7.4+.

Encore Events was built for the [McMinnville Chess Club](https://macchess.org) website that features recurring Wednesday club meetings. It works for any TEC site that needs recurring events. Every recurring event is a real calendar entry that you can edit on its own.

If you find this plugin useful, consider [making a donation](https://macchess.org/donate) to the McMinnville Chess Club!


## Quick start

1. Install and activate The Events Calendar (free). Then install and activate Encore Events.
2. Edit or create the event that starts the series (for example "Wednesday night club meeting").
3. In the Recurring Events meta box on a TEC event, choose a pattern (Weekly with Wednesday checked), an end (like 12 occurrences), and a creation mode.
4. Save the event.
5. Go to Recurring Events to see what the series created. The Tools page has the cron run log.

"Immediately" creates the events right away. It works in batches so a long schedule doesn't time out the save.

[WP-Cron](https://developer.wordpress.org/plugins/cron/understanding-wp-cron-scheduling/) creates upcoming events for a rolling window (8 weeks by default) and tops it up every day. Click "Save and create events" to fill the window right away. [WP-Crontrol](https://wordpress.org/plugins/wp-crontrol/) is supported (and recommended!).


## Recurring events

A recurring event is a normal event with the same title as the original. It has its own date. The series starts on the next scheduled date after the original.

Draft recurring events get " (DRAFT)" added to the title. Encore Events never sets the slug. WordPress and your slug plugins make it the same way they do for any event.

Editing a recurring event's content, tickets, or venue detaches it from the series (there's also a "Detach from series" link). Detached events are skipped by "Update future recurring events".

A recurring event can't start a series of its own.


## Limitations

- You can't add an existing event to a series. A series always starts from a new original.
- Encore Events doesn't flush page caches. A new event may not show on a cached page until the cache expires.
- Cron failures show on the Tools page and on the series' original event. Encore Events never sends email.
- The holiday list has only 11 US federal holidays, Christmas Eve, New Year's Eve, and Easter (optional). Other holidays need the `encore_holidays` filter or an excluded date in Settings.
- Tickets are copied for Event Tickets (Tickets Commerce). Attendees, orders, and sales counts are never copied.
- "Update future recurring events" copies what's saved. Save the original first.
- Events Calendar Pro isn't required. If it's active, don't use both kinds of recurrence on the same event.


## Uninstall

Deleting Encore Events removes its settings, run log, and scheduled tasks. Your events stay.


## License

GPLv2 or later.
