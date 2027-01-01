<?php

declare(strict_types=1);

namespace App\Support;

use Generator;
use Illuminate\Support\Arr;
use PhpOffice\PhpSpreadsheet\Calculation\Calculation;
use PhpOffice\PhpSpreadsheet\Cell\IValueBinder;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;

/**
 * Reads a CSV one record at a time, the way PhpSpreadsheet's CSV reader does
 * under Laravel Excel's import settings (encoding detection, BOM, "sep="
 * line, delimiter inference, TRUE/FALSE, empty fields), without building a
 * workbook of every cell.
 *
 * The only part that still reads the whole file at once is the conversion of
 * a file that is not UTF-8 (UTF-16, Windows-1252...), as before.
 */
final class StreamingCsvReader extends Csv
{
    /**
     * A reader set up from config('excel.imports.csv'), as Laravel Excel sets
     * up the one it imports with.
     */
    public static function fromConfig(): self
    {
        $config = (array) config('excel.imports.csv', []);
        $reader = new self;

        $reader->setDelimiter(Arr::get($config, 'delimiter', ','));
        $reader->setEnclosure(Arr::get($config, 'enclosure', '"'));
        $reader->setEscapeCharacter(Arr::get($config, 'escape_character', '\\'));
        $reader->setContiguous((bool) Arr::get($config, 'contiguous', false));
        $reader->setInputEncoding(Arr::get($config, 'input_encoding', 'UTF-8'));
        $reader->setTestAutoDetect((bool) Arr::get($config, 'test_auto_detect', true));

        return $reader;
    }

    /**
     * The file's records, keyed by row number (1 = the first record). Each
     * field is a string or a boolean, or null where PhpSpreadsheet would not
     * create a cell (an empty field). In contiguous mode records without a
     * value are left out and the rows are numbered without them.
     *
     * @param  IValueBinder  $binder  the binder values are bound with (a
     *                                StringValueBinder keeps TRUE/FALSE as text)
     * @return Generator<int, array<int, string|bool|null>>
     */
    public function records(string $filename, IValueBinder $binder): Generator
    {
        $autoDetect = null;
        if ($this->testAutodetect && PHP_VERSION_ID < 90000) {
            $previous = @ini_set('auto_detect_line_endings', '1');
            $autoDetect = is_string($previous) ? $previous : null;
        }

        try {
            $this->open($filename);

            $delimiter = $this->delimiter ?? '';
            $escape = $this->getEscapeCharacter();
            $keepBooleanText = method_exists($binder, 'getBooleanConversion') && $binder->getBooleanConversion();
            $true = $this->getTrue ?? Calculation::getTRUE();
            $false = $this->getFalse ?? Calculation::getFALSE();

            $row = 0;
            while (is_array($fields = $escape !== '' ? @fgetcsv($this->fileHandle, 0, $delimiter, $this->enclosure, $escape) : fgetcsv($this->fileHandle, 0, $delimiter, $this->enclosure, $escape))) {
                $values = [];
                $hasValue = false;

                foreach ($fields as $field) {
                    if ($keepBooleanText) {
                        $field ??= '';
                    } elseif ($field === null) {
                        $field = '';
                    } elseif (strcasecmp((string) $true, $field) === 0 || strcasecmp('true', $field) === 0) {
                        $field = true;
                    } elseif (strcasecmp((string) $false, $field) === 0 || strcasecmp('false', $field) === 0) {
                        $field = false;
                    }

                    if ($field !== '' || $this->preserveNullString) {
                        $values[] = $field;
                        $hasValue = true;
                    } else {
                        $values[] = null;
                    }
                }

                if ($this->contiguous && ! $hasValue) {
                    continue;
                }

                yield ++$row => $hasValue ? $values : [];
            }
        } finally {
            if (is_resource($this->fileHandle ?? null)) {
                fclose($this->fileHandle);
            }
            if ($autoDetect !== null) {
                @ini_set('auto_detect_line_endings', $autoDetect);
            }
        }
    }

    /**
     * Open the file as PhpSpreadsheet's CSV reader does: refuse what it
     * cannot read, settle the encoding, skip the BOM and a "sep=" line, and
     * infer the delimiter when none is set.
     */
    private function open(string $filename): void
    {
        if (! $this->canRead($filename)) {
            throw new ReaderException($filename.' is an Invalid Spreadsheet file.');
        }
        if ($this->inputEncoding === 'UTF-8') {
            $encoding = self::guessEncodingBom($filename);
            if ($encoding !== '') {
                $this->inputEncoding = $encoding;
            }
        }
        if ($this->inputEncoding === self::GUESS_ENCODING) {
            $encoding = self::guessEncodingBom($filename);
            if ($encoding === '') {
                $encoding = self::guessEncodingWithoutBom($filename);
            }
            $this->inputEncoding = $encoding === '' ? $this->fallbackEncoding : $encoding;
        }

        $this->openFile($filename);
        if ($this->inputEncoding !== 'UTF-8') {
            $this->convertNonUtf8($filename);
        }

        $this->skipBOM();
        $this->checkSeparator();
        $this->inferSeparator();
    }

    /**
     * Csv::guessEncoding()'s answer for a file without a BOM, read a
     * megabyte at a time rather than all at once: the first line feed of
     * each UTF-32/UTF-16 form on its own boundary names that encoding, else
     * valid UTF-8 is UTF-8, else '' (the fallback).
     */
    private static function guessEncodingWithoutBom(string $filename): string
    {
        $patterns = [
            'UTF-32BE' => self::UTF32BE_LF,
            'UTF-32LE' => self::UTF32LE_LF,
            'UTF-16BE' => self::UTF16BE_LF,
            'UTF-16LE' => self::UTF16LE_LF,
        ];
        $first = array_fill_keys(array_keys($patterns), null);

        $handle = @fopen($filename, 'rb');
        if ($handle === false) {
            return '';
        }

        $offset = 0;
        $overlap = '';
        $pending = '';
        $utf8 = true;

        try {
            while (($chunk = fread($handle, 1048576)) !== false && $chunk !== '') {
                $window = $overlap.$chunk;
                foreach ($patterns as $encoding => $pattern) {
                    if ($first[$encoding] === null && ($position = strpos($window, $pattern)) !== false) {
                        $first[$encoding] = $offset - strlen($overlap) + $position;
                    }
                }
                $overlap = substr($window, -3);
                $offset += strlen($chunk);

                if ($utf8) {
                    $text = $pending.$chunk;
                    $complete = self::completeUtf8Length($text);
                    $utf8 = preg_match('//u', substr($text, 0, $complete)) === 1;
                    $pending = substr($text, $complete);
                }
            }
        } finally {
            fclose($handle);
        }

        foreach ($patterns as $encoding => $pattern) {
            if ($first[$encoding] !== null && $first[$encoding] % strlen($pattern) === 0) {
                return $encoding;
            }
        }

        return $utf8 && preg_match('//u', $pending) === 1 ? 'UTF-8' : '';
    }

    /**
     * How much of $text ends on a whole UTF-8 character: a multi-byte
     * sequence cut off at the end is left for the next chunk.
     */
    private static function completeUtf8Length(string $text): int
    {
        $length = strlen($text);

        for ($i = $length - 1; $i >= 0 && $i >= $length - 4; $i--) {
            $byte = ord($text[$i]);
            if ($byte < 0x80) {
                return $length;
            }
            if ($byte >= 0xC0) {
                $needed = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : 2);

                return $i + $needed <= $length ? $length : $i;
            }
        }

        return $length;
    }
}
