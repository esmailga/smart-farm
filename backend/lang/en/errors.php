<?php

// Pages shown when something goes wrong, by HTTP status.
return [
    'back' => 'Back to the first page',
    '401' => ['title' => 'Sign in first', 'text' => 'This page opens only after you sign in.'],
    '402' => ['title' => 'Subscription needed', 'text' => 'This page needs an active subscription.'],
    '403' => ['title' => 'You cannot open this page', 'text' => 'Your account does not have access to it. Ask the organization owner if you need it.'],
    '404' => ['title' => 'Page not found', 'text' => 'The page may have been moved or deleted, or the link is not complete.'],
    '419' => ['title' => 'The page has expired', 'text' => 'It was open for too long. Go back, refresh the page and try again.'],
    '429' => ['title' => 'Too many tries', 'text' => 'Wait a minute, then try again.'],
    '500' => ['title' => 'Something went wrong', 'text' => 'The mistake is on our side. Try again in a few minutes.'],
    '503' => ['title' => 'Back shortly', 'text' => 'The system is being updated. Try again in a few minutes.'],
];
