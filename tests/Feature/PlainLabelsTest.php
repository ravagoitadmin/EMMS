<?php

namespace Tests\Feature;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Screens say things the same, plain way: "Date Submitted", "Date Requested", "Date & Time" and so on, and no field
 * is left showing its database name.
 */
class PlainLabelsTest extends TestCase
{
    /** Wording that was replaced, so it does not come back. */
    private const UNCLEAR_LABELS = [
        'Timestamp', 'When', 'Date/Time', 'Logged At', 'Log Date', 'Created', 'Created At', 'Created By', 'Date Entered',
        'Added At', 'Date Noted', 'Last Updated At', 'Last Changed', 'Requested', 'Requested On', 'Requested Date & Time',
        'Submitted On', 'Closed', 'Closed On', 'Closed Date', 'Inspected On', 'Assigned On', 'Assigned At',
        'Last Assigned At', 'Scanned On', 'Scheduled', 'Acknowledged At', 'Disregarded At', 'Detected', 'Detected At',
        'Detected at', 'Received', 'Received At', 'Received at', 'Reported at', 'Processed', 'Due Effectivity Date',
        'Update Note',
    ];

    public function test_no_screen_uses_the_old_unclear_labels(): void
    {
        $unclear = implode('|', array_map(fn (string $label): string => preg_quote($label, '~'), self::UNCLEAR_LABELS));

        $this->assertSame([], $this->findAll("~->label\\('(?:{$unclear})'\\)~"));
    }

    public function test_no_field_shows_its_database_name(): void
    {
        $component = '\b\w*(?:Column|Entry|Input|Filter|Upload|Picker|Select|Textarea|Toggle|Checkbox|Radio)::make\(';
        $unlabelled = [];

        foreach ($this->filamentFiles() as $path => $code) {
            preg_match_all("~{$component}'(?:(?:wo|wol|wolu|won|mt|mtl|etct|ets|rs|eqm|eqmm|eqmc)_[a-z_]+|logged_at|status_id)'\\)~", $code, $found, PREG_OFFSET_CAPTURE);

            foreach ($found[0] as [$field, $at]) {
                // Only this field's own chain: up to the next field, or the end of the list it is in.
                $chain = preg_split("~{$component}|\n\s*\]\)~", substr($code, $at + strlen($field)))[0];

                if (! preg_match('~->(label|hiddenLabel|heading|hidden)\(~', $chain)) {
                    $unlabelled[] = $path.': '.$field;
                }
            }
        }

        $this->assertSame([], $unlabelled);
    }

    /**
     * @return list<string>
     */
    private function findAll(string $pattern): array
    {
        $matches = [];

        foreach ($this->filamentFiles() as $path => $code) {
            preg_match_all($pattern, $code, $found);

            foreach ($found[0] as $match) {
                $matches[] = $path.': '.$match;
            }
        }

        return $matches;
    }

    /**
     * @return array<string, string> the code of every screen, keyed by its path
     */
    private function filamentFiles(): array
    {
        $files = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Filament'), FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1))] = file_get_contents($file->getPathname());
        }

        return $files;
    }
}
