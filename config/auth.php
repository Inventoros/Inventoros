<?php

use App\Domains\Organizations\Models\User;
use App\Domains\Sales\Models\CustomerContact;

return [

    /*
    |--------------------------------------------------------------------------
    | Public Registration
    |--------------------------------------------------------------------------
    |
    | Whether the public self-registration routes are enabled. Off by default:
    | the installer provisions the first admin and organization, and a
    | self-registered account is org-less with no permissions. Operators who
    | want open sign-up (and who add their own organization onboarding) can
    | opt in with REGISTRATION_ENABLED=true.
    |
    */

    'registration_enabled' => env('REGISTRATION_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Authentication Defaults
    |--------------------------------------------------------------------------
    |
    | This option defines the default authentication "guard" and password
    | reset "broker" for your application. You may change these values
    | as required, but they're a perfect start for most applications.
    |
    */

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Guards
    |--------------------------------------------------------------------------
    |
    | Next, you may define every authentication guard for your application.
    | Of course, a great default configuration has been defined for you
    | which utilizes session storage plus the Eloquent user provider.
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | Supported: "session"
    |
    */

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        'api' => [
            'driver' => 'sanctum',
            'provider' => 'users',
        ],

        // Customer portal contacts. A separate guard and provider, so a
        // contact's session key never satisfies a staff route (`auth:web`)
        // and a staff session never satisfies a portal route.
        'customer' => [
            'driver' => 'session',
            'provider' => 'customer_contacts',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | User Providers
    |--------------------------------------------------------------------------
    |
    | All authentication guards have a user provider, which defines how the
    | users are actually retrieved out of your database or other storage
    | system used by the application. Typically, Eloquent is utilized.
    |
    | If you have multiple user tables or models you may configure multiple
    | providers to represent the model / table. These providers may then
    | be assigned to any extra authentication guards you have defined.
    |
    | Supported: "database", "eloquent"
    |
    */

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],

        'customer_contacts' => [
            'driver' => 'eloquent',
            'model' => CustomerContact::class,
        ],

        // 'users' => [
        //     'driver' => 'database',
        //     'table' => 'users',
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Resetting Passwords
    |--------------------------------------------------------------------------
    |
    | These configuration options specify the behavior of Laravel's password
    | reset functionality, including the table utilized for token storage
    | and the user provider that is invoked to actually retrieve users.
    |
    | The expiry time is the number of minutes that each reset token will be
    | considered valid. This security feature keeps tokens short-lived so
    | they have less time to be guessed. You may change this as needed.
    |
    | The throttle setting is the number of seconds a user must wait before
    | generating more password reset tokens. This prevents the user from
    | quickly generating a very large amount of password reset tokens.
    |
    */

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],

        'customer_contacts' => [
            'provider' => 'customer_contacts',
            'table' => 'customer_contact_password_reset_tokens',
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Password Confirmation Timeout
    |--------------------------------------------------------------------------
    |
    | Here you may define the number of seconds before a password confirmation
    | window expires and users are asked to re-enter their password via the
    | confirmation screen. By default, the timeout lasts for three hours.
    |
    */

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    /*
    |--------------------------------------------------------------------------
    | Breached Password Check
    |--------------------------------------------------------------------------
    |
    | New passwords are checked against the Have I Been Pwned breach list.
    | Only the first five characters of the password's SHA-1 hash leave the
    | server. If the service cannot be reached the password is accepted, so
    | an installation without internet access keeps working; set this to
    | false to skip the lookup entirely.
    |
    */

    'password_check_breached' => (bool) env('PASSWORD_CHECK_BREACHED', true),

    /*
    |--------------------------------------------------------------------------
    | API Sign-in Token Lifetime
    |--------------------------------------------------------------------------
    |
    | Days a token issued by POST /api/v1/login stays valid. Sign in again for
    | a new one. Tokens issued before this setting existed keep their expiry.
    | Values below 1 are treated as 1.
    |
    */

    'api_login_token_days' => (int) env('API_LOGIN_TOKEN_DAYS', 30),

];
