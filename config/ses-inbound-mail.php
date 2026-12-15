<?php

declare(strict_types=1);

use Pushery\SesInboundMail\Support\EnvSwitch;

return [

    /*
    |--------------------------------------------------------------------------
    | SES Inbound Mail for Laravel
    |--------------------------------------------------------------------------
    |
    | Amazon SES receives a mail, stores it in a bucket, the transit, and has Amazon SNS report it
    | to this application. The package takes the original over onto a disk of the application and
    | hands the mail to it. Published to config/ses-inbound-mail.php with
    | `php artisan vendor:publish --tag=ses-inbound-mail-config`.
    |
    | Read environment values with env() here and nowhere else: outside a config file env()
    | returns null once the application caches its config.
    |
    */

    /*
    | The topics of Amazon SNS the endpoint takes messages from, by their ARN, separated by commas
    | in SES_INBOUND_MAIL_TOPICS. A message from any other topic is refused with 403, and so is
    | every message while the list is empty. The topic of `aws.topic` below, which
    | `php artisan ses-inbound-mail:setup-aws` subscribes the endpoint to, has to be one of them,
    | and the setup fails while it is not.
    */
    'topics' => is_string($topics = env('SES_INBOUND_MAIL_TOPICS'))
        ? array_values(array_filter(array_map(trim(...), explode(',', $topics)), static fn (string $topic): bool => $topic !== ''))
        : [],

    /*
    | Where SNS delivers its messages: the path of the endpoint, the host it answers on (null for
    | every host, or the API host of the application) and its middleware. The endpoint checks the
    | signature of every message itself, so it needs no session, no CSRF token and no sign-in.
    */
    'route' => [
        'path' => is_string($path = env('SES_INBOUND_MAIL_PATH')) && trim($path, " \t/") !== '' ? trim($path, " \t/") : 'ses-inbound-mail/notifications',
        'domain' => is_string($domain = env('SES_INBOUND_MAIL_DOMAIN')) && trim($domain) !== '' ? trim($domain) : null,
        'middleware' => [],
    ],

    /*
    | The disk SES stores the mails on until they are taken over: the bucket of the transit.
    */
    'transit_disk' => is_string($transit = env('SES_INBOUND_MAIL_TRANSIT_DISK')) && trim($transit) !== '' ? trim($transit) : 'ses-transit',

    /*
    | Where the original of every mail goes, byte for byte, before the application receives it: a
    | disk of the application and a directory on it. Once a mail is taken over, the archive holds
    | its only copy, so the disk has to be one that every web server and worker reads and that
    | survives a deploy, a bucket for example. The default `local` suits only a single server whose
    | disk outlasts its deploys. The transit keeps nothing for a person to look at, because its
    | lifecycle removes whatever is older than fourteen days.
    */
    'archive' => [
        'disk' => is_string($archive = env('SES_INBOUND_MAIL_ARCHIVE_DISK')) && trim($archive) !== '' ? trim($archive) : 'local',
        'directory' => is_string($directory = env('SES_INBOUND_MAIL_ARCHIVE_DIRECTORY')) ? trim($directory, " \t/") : 'inbound-mail',
    ],

    /*
    | How many days after its handover a mail keeps its row and its original on the archive disk.
    | The row names the sender and the recipients, so neither should outlast what the application
    | keeps of the mail. Once it is set, a daily `model:prune` deletes both; null keeps them until
    | the application removes them.
    */
    'retention' => [
        'days' => is_numeric($days = env('SES_INBOUND_MAIL_RETENTION_DAYS')) && (int) $days >= 1
            ? (int) $days
            : null,
    ],

    /*
    | The queue the takeover of a mail runs on, and how often it is tried before it fails. A takeover
    | that fails for good leaves the mail in transit or, once its original is on the archive disk,
    | with its row, and the reconciliation finds it again either way.
    */
    'queue' => [
        'connection' => is_string($connection = env('SES_INBOUND_MAIL_QUEUE_CONNECTION')) && trim($connection) !== '' ? trim($connection) : null,
        'name' => is_string($queue = env('SES_INBOUND_MAIL_QUEUE')) && trim($queue) !== '' ? trim($queue) : null,
        'tries' => is_numeric($tries = env('SES_INBOUND_MAIL_TAKEOVER_TRIES')) && (int) $tries >= 1
            ? (int) $tries
            : 5,
    ],

    /*
    | What `php artisan ses-inbound-mail:setup-aws` sets up in AWS, and checks with --check: the
    | bucket of the transit and the prefix SES stores under, the topic SES reports to, the receipt
    | rule of this application in the rule set `inbound` every application of the account shares,
    | the recipients it takes (addresses or domains, separated by commas), the endpoint SNS delivers
    | to, and the IAM user the application runs under. The lifecycle of the bucket is the same for
    | every application and is no setting.
    |
    | runtime_recipients gives the application a second receipt rule for recipients it adds at runtime
    | through Pushery\SesInboundMail\Aws\RuntimeRecipients, and lets its user describe and update
    | receipt rules in the region of the setup. AWS defines no resource for a receipt rule, so that right
    | reaches every rule of the account in the region: keep it to an account of the application's own.
    */
    'aws' => [
        'region' => is_string($region = env('SES_INBOUND_MAIL_AWS_REGION')) && trim($region) !== '' ? trim($region) : 'eu-central-1',
        'account' => env('SES_INBOUND_MAIL_AWS_ACCOUNT'),
        'bucket' => env('SES_INBOUND_MAIL_BUCKET'),
        'prefix' => is_string($prefix = env('SES_INBOUND_MAIL_PREFIX')) ? trim($prefix) : 'inbound/',
        'topic' => env('SES_INBOUND_MAIL_TOPIC'),
        'rule' => env('SES_INBOUND_MAIL_RULE'),
        'recipients' => is_string($recipients = env('SES_INBOUND_MAIL_RECIPIENTS'))
            ? array_values(array_filter(array_map(trim(...), explode(',', $recipients)), static fn (string $recipient): bool => $recipient !== ''))
            : [],
        'endpoint' => env('SES_INBOUND_MAIL_ENDPOINT'),
        'user' => env('SES_INBOUND_MAIL_IAM_USER'),
        // `true`, `(true)`, `1`, `yes` and `on` switch it on, `false`, `(false)`, `0`, `no` and `off`
        // switch it off, in any case. A missing or empty value keeps it off, and so do `empty`,
        // `(empty)`, `null` and `(null)`, which env() turns into an empty string or null. Any other
        // value stops the boot with an error that names the variable.
        'runtime_recipients' => EnvSwitch::read(env('SES_INBOUND_MAIL_RUNTIME_RECIPIENTS'), false, 'SES_INBOUND_MAIL_RUNTIME_RECIPIENTS'),
    ],

    /*
    | A model of the application in the place of a model of this package, keyed by the package's
    | class. A class that does not extend the package's is ignored.
    |
    | Pushery\SesInboundMail\Models\InboundMail::class => App\Models\InboundMail::class,
    */
    'models' => [],

];
