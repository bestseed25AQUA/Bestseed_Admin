<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Check for stale driver tracking every 5 minutes and alert vendor + admin
Schedule::command('tracking:check-stale')->everyFiveMinutes();

// Warn farmers before their Farm Management subscription lapses.
//
// Once a day, mid-morning: the reminder is a prompt to ring the helpline, so
// it should arrive when someone is there to answer. The command is idempotent
// — it records each reminder before sending — so a double run is harmless.
Schedule::command('subscriptions:notify-expiry')->dailyAt('10:00');

// Remind a farm's people when nothing has been fed all day.
//
// Twice: 1 PM, while there is still time to feed and record it, and 6 PM as a
// last call before the day is out. A farm is skipped the moment ONE meal is
// recorded in ANY of its tanks, so nobody is nagged about a farm they have
// already dealt with.
//
// Times are Asia/Kolkata — config/app.php sets the app timezone, and the
// scheduler reads it — so these are 1 PM and 6 PM as the farmer experiences
// them, not UTC.
//
// `withoutOverlapping`: the command walks every farm and every member, and on
// a slow database the 1 PM run could still be going when the next minute's
// scheduler tick arrives. It is idempotent regardless — each reminder is
// claimed under a unique index before it is sent — but not starting a second
// copy is cheaper than having it collide.
Schedule::command('feed:notify-missing --slot=afternoon')
    ->dailyAt('13:00')
    ->withoutOverlapping();

Schedule::command('feed:notify-missing --slot=evening')
    ->dailyAt('18:00')
    ->withoutOverlapping();

// Alert a farm's people when its feed store has dropped below their own limit.
//
// 9 AM, once a day. A feed shortage is answered by BUYING feed, so the alert
// has to land while dealers are open and the day can still be rearranged
// around it — not at 6 PM when nothing can be done until tomorrow.
//
// Only farms that are actually low are touched, and the claim row is keyed to
// the date, so a farm that stays low is mentioned once each morning and stops
// the day its store is topped back up above the limit.
Schedule::command('feed:notify-low-store')
    ->dailyAt('09:00')
    ->withoutOverlapping();
