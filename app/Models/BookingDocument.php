<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\DeletesReplacedFiles;
use App\Notifications\BookingDocumentReviewed;
use App\Services\Mail\TenantMailer;
use App\Support\StoredFiles;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use LogicException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class BookingDocument extends Model
{
    use BelongsToTenant, DeletesReplacedFiles, LogsActivity;

    /**
     * Document types, shared by the tenant booking form and the customer portal so both upload
     * the same set of per-type fields. Mirrors App\Enums\DocumentType (kept as a constant for
     * existing callers).
     */
    public const TYPES = [
        'passport' => 'Passport',
        'pp_photo' => 'PP size photo',
        'visa' => 'Visa',
        'insurance' => 'Insurance',
        'other' => 'Other documents',
    ];

    public const STATUS_UPLOADED = 'uploaded';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_REJECTED = 'rejected';

    /**
     * "Pending" means nothing has been uploaded yet, so no stored file ever has it.
     */
    public const STATUSES = [
        'pending' => 'Pending',
        self::STATUS_UPLOADED => 'Uploaded',
        self::STATUS_VERIFIED => 'Verified',
        self::STATUS_REJECTED => 'Rejected',
    ];

    /**
     * Upload rules, shared by both panels: accepted MIME types and size limits in kilobytes.
     */
    public const ACCEPTED_MIME_TYPES = ['application/pdf', 'image/jpeg', 'image/jpg', 'image/png'];

    public const MIN_SIZE_KB = 10;

    public const MAX_SIZE_KB = 5120;

    public const UPLOAD_RULES_HINT = 'You can select several files at once. Accepted: PDF, JPG, PNG — 10 KB to 5 MB per file.';

    /**
     * "Other documents" are always optional extras, capped per booking (booking-level files).
     */
    public const MAX_OTHER_FILES = 5;

    public const OTHER_UPLOAD_HINT = 'Optional. Up to 5 files in total — select several at once. PDF, JPG, PNG, 10 KB to 5 MB each.';

    /**
     * Where one required document stands, given the files uploaded for it: a new upload waits for
     * review, otherwise a verified file settles it.
     *
     * @param  Collection<int, self>  $documents
     */
    public static function statusOf(Collection $documents): string
    {
        foreach ([self::STATUS_UPLOADED, self::STATUS_VERIFIED, self::STATUS_REJECTED] as $status) {
            if ($documents->contains('status', $status)) {
                return $status;
            }
        }

        return 'pending';
    }

    /**
     * How many more booking-level "other" files this booking can take.
     */
    public static function otherFilesRemaining(Booking $booking): int
    {
        $used = $booking->documents()->where('doc_type', 'other')->whereNull('booking_traveler_id')->count();

        return max(0, self::MAX_OTHER_FILES - $used);
    }

    /**
     * Adds newly uploaded files to a booking, one row per file, awaiting verification. It only
     * ever adds: earlier files stay until staff remove them. Unknown doc types are ignored. Pass `$traveler` to file them under one of the booking's travellers (it must belong
     * to this booking). Returns how many documents were added.
     *
     * @param  array<string, array<int, string>|string|null>  $filePathsByType
     */
    public static function addCustomerUploads(Booking $booking, array $filePathsByType, string $uploadedBy, ?BookingTraveler $traveler = null): int
    {
        if ($traveler !== null && $traveler->booking_id !== $booking->getKey()) {
            throw new LogicException('That traveller is not part of this booking.');
        }

        $added = 0;

        foreach (array_intersect_key($filePathsByType, self::TYPES) as $docType => $filePaths) {
            $filePaths = array_values(array_filter((array) $filePaths));

            if ($docType === 'other' && $traveler === null) {
                $remaining = self::otherFilesRemaining($booking);

                foreach (array_slice($filePaths, $remaining) as $overLimit) {
                    StoredFiles::delete('local', $overLimit);
                }

                $filePaths = array_slice($filePaths, 0, $remaining);
            }

            foreach ($filePaths as $filePath) {
                $booking->documents()->create([
                    'booking_traveler_id' => $traveler?->getKey(),
                    'doc_type' => $docType,
                    'file_path' => $filePath,
                    'status' => self::STATUS_UPLOADED,
                    'uploaded_by' => $uploadedBy,
                ]);
                $added++;
            }
        }

        return $added;
    }

    public static function fileColumns(): array
    {
        return ['file_path' => 'local'];
    }

    protected static function booted(): void
    {
        static::updated(function (self $document): void {
            if ($document->wasChanged('status') && in_array($document->status, [self::STATUS_VERIFIED, self::STATUS_REJECTED], true)) {
                if ($customer = $document->booking?->customer) {
                    app(TenantMailer::class)->send($document->tenant_id, $customer, new BookingDocumentReviewed($document));
                }
            }
        });
    }

    protected $fillable = [
        'tenant_id',
        'booking_id',
        'booking_traveler_id',
        'doc_type',
        'file_path',
        'status',
        'uploaded_by',
        'reviewed_by_staff_id',
        'reviewed_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function traveler(): BelongsTo
    {
        return $this->belongsTo(BookingTraveler::class, 'booking_traveler_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('booking_document')
            ->logFillable()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
