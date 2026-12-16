<?php

/*
 * The staff/partner console (catapp-admin): links in emails, and the
 * lifetimes of invitation and password-reset links (M1 spec § 7.1).
 */
return [

    // Base URL of the console, without a trailing slash. Email links point here.
    'url' => rtrim((string) env('CONSOLE_URL', 'http://localhost:4360'), '/'),

    'invitation_ttl_hours' => 72,

    'password_reset_ttl_minutes' => 60,

];
