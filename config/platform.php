<?php

return [

    /*
     * The first Super Admin, created by SuperAdminSeeder when none exists yet.
     */
    'super_admin' => [
        'name' => env('SUPER_ADMIN_NAME'),
        'email' => env('SUPER_ADMIN_EMAIL'),
        'password' => env('SUPER_ADMIN_PASSWORD'),
    ],

];
