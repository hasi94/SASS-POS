<?php

/*
|--------------------------------------------------------------------------
| Notifications: numbers, and only numbers
|--------------------------------------------------------------------------
|
| T-040. The way `config/finance.php` is: every value here is a count or a
| number of seconds. Nothing here names a provider, a channel, a reason code
| or a credential - the configurable provider set is a closed constant in the
| package (T-040 D-4), because a provider a shop could switch on from the
| environment before its driver exists would be a real send by configuration.
|
| Every value is validated where it is used, against the range written beside
| it, and a value outside the range fails with an error that names the key
| (`Flexipos\Notifications\Support\NotificationsSettings`). A bad number never
| silently becomes a default.
|
| It lives in the host's own `config/`, next to `finance.php`, because no
| package ships its own config directory.
|
*/

return [

    /*
    | How many times one delivery is attempted before it is failed with
    | `max_attempts_exceeded`. Range 1 to 20.
    */
    'max_attempts' => (int) env('NOTIFICATIONS_MAX_ATTEMPTS', 5),

    /*
    | The retry back-off after a transient failure: the delay is
    | `min(cap, base * 2^(attempts - 1))` seconds. Both 1 to 86,400, and the
    | cap is never below the base.
    */
    'backoff_base_seconds' => (int) env('NOTIFICATIONS_BACKOFF_BASE_SECONDS', 60),

    'backoff_cap_seconds' => (int) env('NOTIFICATIONS_BACKOFF_CAP_SECONDS', 3600),

    /*
    | How many due deliveries one `notifications:dispatch-due` run re-emits
    | per tenant. Range 1 to 1,000.
    */
    'dispatch_batch' => (int) env('NOTIFICATIONS_DISPATCH_BATCH', 100),

    /*
    | A queued delivery whose event was written this long ago and has not been
    | acted on is re-emitted by the dispatcher (T-040 AC-116). Seconds, 1 to
    | 86,400.
    */
    'redispatch_after_seconds' => (int) env('NOTIFICATIONS_REDISPATCH_AFTER_SECONDS', 300),

    /*
    | How long a delivery row is kept before the retention purge expires and
    | then deletes it. Days, 7 to 3,650. Read only by T-040b's purge; the file
    | is created once, in part 1.
    */
    'retention_days' => (int) env('NOTIFICATIONS_RETENTION_DAYS', 90),

    /*
    | How many rows one purge batch touches. Range 1 to 5,000. Read only by
    | T-040b's purge.
    */
    'purge_batch' => (int) env('NOTIFICATIONS_PURGE_BATCH', 500),

    /*
    | Every list this task ships is paged the same way: the default page and
    | the largest page a caller may ask for. Both 1 to 1,000, and the largest
    | is never below the default.
    */
    'page_size' => (int) env('NOTIFICATIONS_PAGE_SIZE', 25),

    'max_page_size' => (int) env('NOTIFICATIONS_MAX_PAGE_SIZE', 100),

];
