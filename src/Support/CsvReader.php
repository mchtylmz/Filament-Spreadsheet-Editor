<?php

namespace Mivento\FilamentSpreadsheetEditor\Support;

use Generator;
use Illuminate\Http\UploadedFile;
use RuntimeException;

class CsvReader
{
    public function __construct(
        protected CsvImportStore $store,
    ) {
        //
    }

    public function detectDelimiter(UploadedFile $file): string
    {
        $line = $file->openFile()->current();
        if (! is_string($line)) {
            return ',';
        }

        $counts = [',' => 0, ';' => 0, "\t" => 0];
        $quoted = false;

        for ($i = 0, $length = strlen($line); $i < $length; $i++) {
            if ($line[$i] === '"') {
                $quoted = ! $quoted;
            } elseif (! $quoted && isset($counts[$line[$i]])) {
                $counts[$line[$i]]++;
            }
        }

        return array_search(max($counts), $counts, true) ?: ',';
    }

    protected function delimiter(string $token): string
    {
        return $this->store->metadata($token)['delimiter'] ?? ',';
    }

    /**
     * @return array<int, string>
     */
    public function headers(string $token): array
    {
        $delimiter = $this->delimiter($token);
        $stream = $this->store->readStream($token);

        try {
            // Strip the UTF-8 BOM before parsing a quoted first field.
            if (stream_get_meta_data($stream)['seekable'] && fread($stream, 3) !== "\xEF\xBB\xBF") {
                rewind($stream);
            }
            $headers = fgetcsv($stream, separator: $delimiter, escape: '');
        } finally {
            fclose($stream);
        }

        if (! is_array($headers)) {
            throw new RuntimeException('The CSV file does not contain a header row.');
        }

        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]) ?? (string) $headers[0];
        $headers = array_map(fn (mixed $header): string => trim((string) $header), $headers);

        if (! mb_check_encoding($headers, 'UTF-8')) {
            throw new RuntimeException('Save the CSV file as UTF-8 and try again.');
        }

        if (in_array('', $headers, true)) {
            throw new RuntimeException('CSV headers cannot be empty.');
        }

        if (count(array_unique($headers)) !== count($headers)) {
            throw new RuntimeException('CSV headers must be unique.');
        }

        return $headers;
    }

    /**
     * @return Generator<int, array{line: int, values: array<string, string|null>}>
     */
    public function rows(string $token): Generator
    {
        $headers = $this->headers($token);
        $delimiter = $this->delimiter($token);
        $stream = $this->store->readStream($token);

        try {
            fgetcsv($stream, separator: $delimiter, escape: '');
            $line = 1;

            while (($values = fgetcsv($stream, separator: $delimiter, escape: '')) !== false) {
                $line++;

                if ($this->emptyRow($values)) {
                    continue;
                }

                if (count($values) !== count($headers)) {
                    throw new RuntimeException("Line {$line} does not match the number of CSV headers.");
                }

                if (! mb_check_encoding($values, 'UTF-8')) {
                    throw new RuntimeException("Line {$line} is not valid UTF-8.");
                }

                yield [
                    'line' => $line,
                    'values' => array_combine($headers, $values),
                ];
            }
        } finally {
            fclose($stream);
        }
    }

    public function countRows(string $token): int
    {
        $count = 0;

        foreach ($this->rows($token) as $_row) {
            $count++;
        }

        return $count;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    protected function emptyRow(array $values): bool
    {
        return collect($values)->every(
            fn (mixed $value): bool => trim((string) $value) === '',
        );
    }
}
