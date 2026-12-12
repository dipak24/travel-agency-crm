<?php

namespace App\Services;

use App\Enums\SubscriberStatus;
use App\Models\Country;
use App\Models\Subscriber;
use App\Rules\PhoneRules;
use App\Support\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Throwable;

/**
 * CSV and Excel import and export of the current tenant's subscribers. An import only adds: it never
 * changes an existing subscriber, and never opts back in an address that unsubscribed.
 */
class SubscriberSpreadsheet
{
    public const FORMATS = ['csv' => 'CSV', 'xlsx' => 'Excel (.xlsx)'];

    public const MAX_ROWS = 5000;

    public const COLUMNS = ['full_name', 'email', 'country', 'mobile_dial_code', 'mobile_number', 'status'];

    private const EXPORT_COLUMNS = [...self::COLUMNS, 'subscribed_at', 'unsubscribed_at'];

    public function __construct(private Subscriptions $subscriptions) {}

    /**
     * @return array{imported: int, skipped: int, failed: int, problems: list<array<string, string>>}
     *
     * @throws ValidationException when the file as a whole can't be used.
     */
    public function import(string $path, string $format): array
    {
        $rows = $this->read($path, $format);
        $tenantId = app(TenantContext::class)->id();
        $countries = Country::query()->active()->get(['id', 'name', 'iso2']);
        $result = ['imported' => 0, 'skipped' => 0, 'failed' => 0, 'problems' => []];
        $seen = [];

        foreach ($rows as $number => $row) {
            $email = Subscriber::normaliseEmail($row['email'] ?? null);
            $wanted = Str::lower($row['country'] ?? '');
            $country = $wanted === '' ? null : $countries->first(
                fn (Country $country): bool => Str::lower($country->name) === $wanted || Str::lower($country->iso2) === $wanted,
            );
            $dialCode = $row['mobile_dial_code'] ?? '';
            $status = Str::lower($row['status'] ?? '') ?: SubscriberStatus::Active->value;

            $validator = Validator::make([
                'full_name' => ($row['full_name'] ?? '') ?: null,
                'email' => $email,
                'country' => $wanted ?: null,
                'mobile_dial_code' => ctype_digit($dialCode) ? "+{$dialCode}" : ($dialCode ?: null),
                'mobile_number' => ($row['mobile_number'] ?? '') ?: null,
                'status' => $status,
            ], [
                'full_name' => ['nullable', 'string', 'max:'.Subscriber::NAME_MAX_LENGTH],
                'email' => ['required', 'string', 'email', 'max:255'],
                'country' => ['nullable', function (string $attribute, mixed $value, callable $fail) use ($country): void {
                    if ($country === null) {
                        $fail('The country is not recognised. Use its name or two-letter code.');
                    }
                }],
                'status' => ['in:'.SubscriberStatus::Active->value.','.SubscriberStatus::Inactive->value],
                ...PhoneRules::for('mobile'),
            ]);

            if ($validator->fails()) {
                $this->reject($result, 'failed', $number, $row, implode(' ', $validator->errors()->all()));

                continue;
            }

            $skipReason = match (true) {
                isset($seen[$email]) => 'Duplicate email in this file.',
                Subscriber::query()->where('email', $email)->exists() => 'Already a subscriber.',
                $this->subscriptions->isSuppressed($tenantId, $email) => 'This address has unsubscribed.',
                default => null,
            };
            $seen[$email] = true;

            if ($skipReason !== null) {
                $this->reject($result, 'skipped', $number, $row, $skipReason);

                continue;
            }

            $data = $validator->validated();
            $subscriber = new Subscriber([
                'full_name' => $data['full_name'] ?? null,
                'email' => $email,
                'country_id' => $country?->id,
                'mobile_dial_code' => $data['mobile_dial_code'] ?? null,
                'mobile_number' => $data['mobile_number'] ?? null,
            ]);
            $subscriber->status = SubscriberStatus::from($status);
            $subscriber->save();
            $result['imported']++;
        }

        return $result;
    }

    /**
     * Writes the sample import file and returns its path.
     */
    public function template(string $format): string
    {
        return $this->write($format, [
            self::COLUMNS,
            ['Asha Gurung', 'asha@example.com', 'Nepal', '+977', '9800000000', 'active'],
        ]);
    }

    /**
     * Writes the given subscribers and returns the file's path. Ids and unsubscribe tokens are
     * never included.
     *
     * @param  iterable<Subscriber>  $subscribers
     */
    public function export(iterable $subscribers, string $format): string
    {
        $rows = function () use ($subscribers) {
            yield self::EXPORT_COLUMNS;

            foreach ($subscribers as $subscriber) {
                yield [
                    $subscriber->full_name,
                    $subscriber->email,
                    $subscriber->country?->name,
                    $subscriber->mobile_dial_code,
                    $subscriber->mobile_number,
                    $subscriber->status->value,
                    $subscriber->subscribed_at?->toDateTimeString(),
                    $subscriber->unsubscribed_at?->toDateTimeString(),
                ];
            }
        };

        return $this->write($format, $rows());
    }

    /**
     * The rows an import rejected, with the reason, ready to correct and upload again.
     *
     * @param  list<array<string, string>>  $problems
     */
    public function problemsFile(array $problems): string
    {
        $columns = ['row', ...self::COLUMNS, 'result', 'reason'];

        return $this->write('csv', [
            $columns,
            ...array_map(fn (array $problem): array => array_map(fn (string $column): string => $problem[$column] ?? '', $columns), $problems),
        ]);
    }

    /**
     * @return array<int, array<string, string>> rows keyed by their line number in the file
     */
    private function read(string $path, string $format): array
    {
        $reader = $format === 'xlsx' ? new XlsxReader : new CsvReader;
        $header = null;
        $columns = [];
        $rows = [];

        try {
            $reader->open($path);

            foreach ($reader->getSheetIterator() as $sheet) {
                $number = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    $number++;
                    $values = array_map($this->cell(...), $row->toArray());

                    if ($header === null) {
                        $header = array_map(fn (string $value): string => Str::lower(trim($value, " \t\u{FEFF}")), $values);
                        // Column name => position, ignoring columns the import doesn't know.
                        $columns = array_flip(array_intersect($header, self::COLUMNS));

                        continue;
                    }

                    if (implode('', $values) === '') {
                        continue;
                    }

                    if (count($rows) >= self::MAX_ROWS) {
                        throw ValidationException::withMessages(['file' => 'A file can have at most '.number_format(self::MAX_ROWS).' rows. Split it and import each part.']);
                    }

                    $rows[$number] = array_map(fn (int $position): string => $values[$position] ?? '', $columns);
                }

                break;
            }
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'The file could not be read. Upload a CSV or .xlsx file like the sample template.']);
        } finally {
            $reader->close();
        }

        if ($header === null || ! in_array('email', $header, true)) {
            throw ValidationException::withMessages(['file' => 'The first row must hold the column names, including "email". Download the sample template.']);
        }

        return $rows;
    }

    private function cell(mixed $value): string
    {
        return trim(match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_float($value) => number_format($value, 0, '', ''),
            // A leading quote is how exports keep spreadsheet programs from reading a value as a formula.
            default => (string) preg_replace("/^'(?=[=+\\-@])/", '', (string) $value),
        });
    }

    /**
     * @param  array{imported: int, skipped: int, failed: int, problems: list<array<string, string>>}  $result
     * @param  array<string, string>  $row
     */
    private function reject(array &$result, string $outcome, int $number, array $row, string $reason): void
    {
        $result[$outcome]++;
        $result['problems'][] = [...$row, 'row' => (string) $number, 'result' => $outcome, 'reason' => $reason];
    }

    /**
     * @param  iterable<array<int, ?string>>  $rows
     */
    private function write(string $format, iterable $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'subscribers');
        $writer = $format === 'xlsx' ? new XlsxWriter : new CsvWriter;
        $writer->openToFile($path);

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues(array_map($this->safeCell(...), $row)));
        }

        $writer->close();

        return $path;
    }

    /**
     * Values a spreadsheet would run as a formula are prefixed with a quote. Plain numbers such as
     * a "+977" dial code are left alone.
     */
    private function safeCell(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 && preg_match('/^[+\-]\d+$/', $value) !== 1 ? "'{$value}" : $value;
    }
}
