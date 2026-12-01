<?php

/*
|--------------------------------------------------------------------------
| Brand / corporate identity
|--------------------------------------------------------------------------
| The umbrella group Centresidence belongs to — shown on the public site so anyone who
| sees the shared SMS sender ID (CRYLAC) or wants to verify us can confirm who we are.
| The group name isn't final: change it here (or BRAND_GROUP_NAME in .env), nowhere else.
| Set to an empty string to hide every mention at once.
*/
return [
    'group' => env('BRAND_GROUP_NAME', 'Crylac Group'),
];
