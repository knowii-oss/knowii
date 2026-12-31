<?php

use App\Constants;
use App\Support\Films\FilmSettings;
use Illuminate\Support\Facades\Schedule;

// The retention periods of the privacy policy (ADR 0030): each period in App\Support\Retention has a task here or a
// configured expiry. RetentionScheduleTest fails when one of these tasks is missing.

// The uploaded images that no post or comment uses for 7 days (#1201, #1273)
Schedule::command('uploads:prune')->dailyAt(Constants::UPLOADS_PRUNE_TIME)->withoutOverlapping()->onOneServer();

// Expired invitations, API tokens, failed jobs, password reset tokens, sessions and cache entries (#1306)
Schedule::command('retention:prune')->dailyAt('03:40')->withoutOverlapping()->onOneServer();

// The expired entries of the database cache, every hour (ADR 0065): a sign-up that nobody finished goes at most an hour
// after the end of its link
Schedule::command('cache:prune-expired')->hourly()->withoutOverlapping(10)->onOneServer();

// Old waitlist contacts, unconfirmed and unsubscribed contacts of the EmailOctopus lists (#77)
Schedule::command('mailing-lists:prune')->dailyAt('03:50')->withoutOverlapping()->onOneServer();

// The storage of the communities (#1909, ADR 0089): the rows of the files are compared with the disks, after the tasks that
// delete files. It logs what is different, and it changes nothing
Schedule::command('storage:compare')->dailyAt('04:10')->withoutOverlapping()->onOneServer();

// The backup of last night (#1182, ADR 0030): the script of the server makes it, and this task tells MAIL_ALERT_TO when it failed or is too
// old. It comes after the night, so that a run that is long has its end
Schedule::command('backups:watch')->dailyAt('07:00')->withoutOverlapping(60)->onOneServer();

// The words of the search (#123, ADR 0099): the ones that are missing or that older rules made, in small parts. A run with nothing
// to do only reads. The lock ends after an hour, so a killed run does not stop the build for a day, and the action lets one run
// at a time work
Schedule::command('search:build')->hourly()->withoutOverlapping(60)->onOneServer();

// The entitlements of the sign-in provider (#1386, ADR 0047): a read for every connected account, spread over the night,
// and the rule memberships that no rule can give any more are cleared. The change calls of the provider are best effort:
// this is the safety net
Schedule::command('entitlements:sync')->dailyAt('02:30')->withoutOverlapping()->onOneServer();

// The mail budget (#1477, ADR 0054): the alert to the operator at 80% of the monthly quota, the hold of the notification
// mail at MAIL_NOTIFICATION_HOLD_PERCENT, and the end of the hold when the numbers are below it again. The run is short
// (the read of the provider has a timeout), so its lock ends after 10 minutes: a killed run never stops the check for a day
Schedule::command('mail:check-budget')->hourly()->withoutOverlapping(10)->onOneServer();

// The reminders of the events (#1482, ADR 0080): 24 hours and 1 hour before the start, for the members who said Yes. Each
// reminder goes once (a guard on the event); a run that comes late skips a reminder whose moment passed. The lock ends after
// 5 minutes, so a killed run does not stop the reminders for long
Schedule::command('events:remind')->everyMinute()->withoutOverlapping(5)->onOneServer();

// The notification emails (#1393, ADR 0084): the members whose moment came get one email about what they did not see. A run
// moves each row that it takes, so a run after a killed one queues nothing twice. The lock ends after 5 minutes
Schedule::command('notifications:mail')->everyMinute()->withoutOverlapping(5)->onOneServer();

// The starts and the ends of the access of the members (#1452, ADR 0088): an access ends at most about a minute after its time.
// A late run or a second one gives the same result, so the lock is short: after 3 minutes a killed run stops nothing.
// `app:health` names the scheduler when this task did not end for 5 minutes
Schedule::command('access:settle')->everyMinute()->withoutOverlapping(3)->onOneServer();

// The live rooms (#1931, ADR 0092): who may be there, which sessions are over, and a room without a session. The lock ends after 3
// minutes, so a killed run stops nothing for long
Schedule::command('rooms:settle')->everyMinute()->withoutOverlapping(3)->onOneServer();

// The films of the recordings (#1939): a film that is made goes to its place. In the background, because a large one takes minutes. One run
// at a time works, whatever this lock says
Schedule::command('films:finish')->everyMinute()->when(FilmSettings::areSet(...))->withoutOverlapping(5)->onOneServer()->runInBackground();

// The reminders before the end of an access (#1452): each one goes once for each end, and none for an end that passed. The lock
// ends after 4 minutes, so a killed run stops nothing for long
Schedule::command('access:remind')->everyFiveMinutes()->withoutOverlapping(4)->onOneServer();

// The questions about a new owner of a community that nobody answered (#1910, ADR 0035): the owner is told one time. The lock ends after
// 4 minutes, so a killed run stops nothing for long
Schedule::command('ownership:settle')->everyFiveMinutes()->withoutOverlapping(4)->onOneServer();

// The access of each member compared with its reasons, every night: a difference is repaired and is an error in the log
Schedule::command('access:compare')->dailyAt('02:50')->withoutOverlapping(60)->onOneServer();

// The plans of the communities (#1910, ADR 0090): a plan whose last day is over ends, a little after midnight in UTC. A run that
// comes late does the same work. `app:health` says when it did not run
Schedule::command('plans:settle')->dailyAt('00:10')->withoutOverlapping(60)->onOneServer();

// The files of deleted content that are still at their place (#1943, ADR 0100): a disk was away, or a process stopped after the
// delete. The last one of the list, because a disk can answer slowly. Two runs at once do no harm, so its lock ends after 5 minutes
Schedule::command('storage:settle')->everyMinute()->withoutOverlapping(5)->onOneServer();
