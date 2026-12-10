# Customer module:

- change label or var name db table name: name to Full lanme
- Base on Nationality mobile number dial code need to auto selected: (Please
  format dial code format) mobileNumber { dialCode: 977, mobileNumber:
  9860472487 isVerified: boolean (default false) }

Note: Please apply this all mobile fiels : I need these fields but format should
be best coding apprach for postgress, standard format.

Emergency Fields:

- Name To Full name
- mobile number: same global format, default primarary contact perse but admin
  can change.

Special Dates:

- Validate Date, and reminder before date foratm, like: date If admin choose
  wedding anivisery date should be past it is only valid for day and month: same
  like think other as well
- Label to proper name ( describe so that layman easily understand)
- Days before: validate only positive number not notify like, 2 days, 7 Days, 10
  days, 15 days. keep limited options.

Notes feidls: Validate max character lenght to allow enter: 500 char

Note: please all validations rules apply in both frontend and backend logics.
and if you need to modify db fields please update in same table with proper
nameing convencation and don't take legacy fields.

# =================================== Leads Module

APP_NAME="Travel SaaS" APP_ENV=local
APP_KEY=base64:2NvrKgdyLrBM8zEn0TkxHrw7kjkx3J7oX1gkEp/D3E4= APP_DEBUG=true
APP_URL=http://localhost:8000

APP_LOCALE=en APP_FALLBACK_LOCALE=en APP_FAKER_LOCALE=en_US

APP_MAINTENANCE_DRIVER=file

# APP_MAINTENANCE_STORE=database

# PHP_CLI_SERVER_WORKERS=4

BCRYPT_ROUNDS=12

LOG_CHANNEL=stack LOG_STACK=single LOG_DEPRECATIONS_CHANNEL=null LOG_LEVEL=debug

DB_CONNECTION=pgsql DB_HOST=pgsql DB_PORT=5432 DB_DATABASE=travel_agency_crm
DB_USERNAME=travel_saas DB_PASSWORD=travel_saas_password

SESSION_DRIVER=database SESSION_LIFETIME=120 SESSION_ENCRYPT=false
SESSION_PATH=/ SESSION_DOMAIN=null

BROADCAST_CONNECTION=log FILESYSTEM_DISK=local QUEUE_CONNECTION=database

CACHE_STORE=database

# CACHE_PREFIX=

MEMCACHED_HOST=127.0.0.1

REDIS_CLIENT=phpredis REDIS_HOST=127.0.0.1 REDIS_PASSWORD=null REDIS_PORT=6379

MAIL_MAILER=log MAIL_SCHEME=null MAIL_HOST=127.0.0.1 MAIL_PORT=2525
MAIL_USERNAME=null MAIL_PASSWORD=null MAIL_FROM_ADDRESS="hello@example.com"
MAIL_FROM_NAME="${APP_NAME}"

AWS_ACCESS_KEY_ID= AWS_SECRET_ACCESS_KEY= AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET= AWS_USE_PATH_STYLE_ENDPOINT=false

VITE_APP_NAME="${APP_NAME}"
