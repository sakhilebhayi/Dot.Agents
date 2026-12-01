<?php

/*
 * The accessibility sweep (EA-6, A-03; scripts/a11y/sweep.mjs). Its sign-in route exists only when the app runs as
 * local or testing AND this flag is on. It is off by default and is never registered in production.
 */
return [
    'sign_in' => (bool) env('A11Y_SIGN_IN', false),
    'email' => env('A11Y_EMAIL', 'a11y@example.test'),
];
