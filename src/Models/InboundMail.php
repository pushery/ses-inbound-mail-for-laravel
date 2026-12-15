<?php

declare(strict_types=1);

namespace Pushery\SesInboundMail\Models;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Override;
use Pushery\SesInboundMail\Models\Concerns\Replaceable;
use Pushery\SesInboundMail\ReceivedMail;
use Pushery\SesInboundMail\ReportedMail;
use RuntimeException;

/**
 * A mail SES reported, one row per id SES gave it, from the notification until the application has
 * received it: where it waits in transit, where its original lies once taken over, its SHA-256 and
 * size, and when it was taken over and handed to the application.
 *
 * @property int $id
 * @property string $message_id
 * @property string|null $sender
 * @property list<string> $recipients
 * @property array<string, string> $verdicts
 * @property string $transit_key
 * @property DateTimeImmutable|null $received_at
 * @property string|null $archive_disk
 * @property string|null $archive_path
 * @property string|null $sha256
 * @property int|null $size
 * @property DateTimeImmutable|null $taken_over_at
 * @property DateTimeImmutable|null $handed_over_at
 * @property bool $found_in_transit
 * @property bool $recipients_from_headers
 * @property DateTimeInterface|null $created_at
 * @property DateTimeInterface|null $updated_at
 */
class InboundMail extends Model
{
    use Prunable;
    use Replaceable;

    /** @var string */
    protected $table = 'ses_inbound_mails';

    /**
     * The default its migration writes, so an instance created without it reads what its row holds.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['found_in_transit' => false, 'recipients_from_headers' => false];

    /** @var list<string> */
    protected $fillable = [
        'message_id',
        'sender',
        'recipients',
        'verdicts',
        'transit_key',
        'received_at',
        'archive_disk',
        'archive_path',
        'sha256',
        'size',
        'taken_over_at',
        'handed_over_at',
        'found_in_transit',
        'recipients_from_headers',
    ];

    /**
     * The attributes of a row for a mail as SES reported it.
     *
     * @return array<string, mixed>
     */
    public static function attributesOf(ReportedMail $mail): array
    {
        $fits = static fn (string $address): bool => strlen($address) <= ReportedMail::LONGEST_ADDRESS;

        return [
            'message_id' => $mail->messageId,
            'sender' => $mail->sender !== null && $fits($mail->sender) ? $mail->sender : null,
            'recipients' => array_values(array_filter($mail->recipients, $fits)),
            'verdicts' => $mail->verdicts,
            'transit_key' => $mail->transitKey,
            'received_at' => $mail->receivedAt,
            'found_in_transit' => $mail->foundInTransit,
            'recipients_from_headers' => $mail->recipientsFromHeaders,
        ];
    }

    /** Whether the original lies on the application's disk and is gone from transit. */
    public function isTakenOver(): bool
    {
        return $this->taken_over_at !== null;
    }

    /**
     * The mail as the application receives it.
     *
     * @throws LogicException when the mail has not been taken over yet
     */
    public function received(): ReceivedMail
    {
        $disk = $this->archive_disk;
        $path = $this->archive_path;
        $sha256 = $this->sha256;
        $size = $this->size;

        if (! $this->isTakenOver() || $disk === null || $path === null || $sha256 === null || $size === null) {
            throw new LogicException(sprintf('The mail %s has not been taken over from transit yet.', $this->message_id));
        }

        return new ReceivedMail($this->message_id, $this->sender, $this->recipients, $this->verdicts, $this->received_at, $disk, $path, $sha256, $size, $this->found_in_transit, $this->recipients_from_headers);
    }

    /**
     * The mails handed to the application longer ago than the retention, and none while no retention
     * is set, for `model:prune`.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $container = Container::getInstance();
        $days = $container->bound(Repository::class)
            ? $container->make(Repository::class)->get('ses-inbound-mail.retention.days')
            : null;

        if (! is_int($days) || $days < 1) {
            return static::model()::query()->whereKey([]);
        }

        return static::model()::query()
            ->whereNotNull('handed_over_at')
            ->where('handed_over_at', '<=', static::boundary(Date::now()->subDays($days)));
    }

    /**
     * A moment as a query against the moments of this model binds it: in the format the model writes them in.
     * The query builder binds a bare reading, which PostgreSQL reads in the session's zone, and compared with a
     * moment written with its offset it would be off by the difference between that zone and the application's.
     */
    public static function boundary(DateTimeInterface $moment): string
    {
        return (string) static::resolve()->fromDateTime($moment);
    }

    /**
     * The format the model writes its moments in. On PostgreSQL it carries the offset, so a `timestamptz` column
     * holds the instant whatever zone the session runs in: a bare reading, Laravel's default, is read in the
     * session's zone, and a session outside the application's zone stored every moment shifted by the difference.
     * MySQL's DATETIME holds no offset and keeps the default, and so does every other engine.
     */
    #[Override]
    public function getDateFormat(): string
    {
        return $this->getConnection()->getDriverName() === 'pgsql' ? 'Y-m-d H:i:sP' : parent::getDateFormat();
    }

    /**
     * Deletes the original on the archive disk before its row goes. Where the disk refuses the
     * deletion and the original is still there, the row stays with it: `model:prune` reports the
     * exception and goes on with the next mail, and the next prune tries again.
     *
     * @throws RuntimeException where the original stays on the archive disk
     */
    protected function pruning(): void
    {
        if ($this->archive_disk === null || $this->archive_path === null) {
            return;
        }

        $disk = Storage::disk($this->archive_disk);

        if (! $disk->delete($this->archive_path) && $disk->exists($this->archive_path)) {
            throw new RuntimeException(sprintf('The original of the mail %s could not be deleted from the disk %s, and its row stays.', $this->message_id, $this->archive_disk));
        }
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'recipients' => 'array',
            'verdicts' => 'array',
            'received_at' => 'immutable_datetime',
            'size' => 'integer',
            'taken_over_at' => 'immutable_datetime',
            'handed_over_at' => 'immutable_datetime',
            'found_in_transit' => 'boolean',
            'recipients_from_headers' => 'boolean',
        ];
    }
}
