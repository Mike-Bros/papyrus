<?php

namespace App\Import\Tachibk;

use App\Import\BackupReader;
use App\Import\BackupSource;
use App\Import\ImportedBackup;
use App\Import\ImportedChapter;
use App\Import\ImportedSeries;
use App\Import\ImportRefused;
use App\Import\ReadingDay;
use App\Support\Suwayomi\Timestamps;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Reads a `.tachibk`, which is a protobuf message inside a gzip, and which Mihon, Tachiyomi
 * and Suwayomi between them all write.
 *
 * ## What this reader is trusted with
 *
 * It runs before anything is validated, on a file from an app this server has never seen, and
 * its output becomes a reader's library. So the two rules it follows are: never guess at a
 * value, and refuse rather than import something that looks wrong.
 *
 * The guessing is the interesting half, because this format invites it. Almost every field in
 * a `.tachibk` *could* be mapped onto something, and several of them are understood well
 * enough to be mapped wrongly. {@see TachibkSchema} records which those are and why each is
 * left alone. In short: a positional index is a sort order rather than a source order, a
 * second read shaped flag (`version`) is not a bookmark, and sync/fetch timestamps
 * (`lastModifiedAt`, `dateFetch`) are not reader dates.
 *
 * ## What a `.tachibk` carries and what it does not
 *
 * Categories, library/non-library state (`favorite`), read marks, bookmarks, last page read,
 * added dates, resume pointers and reading durations all travel in a Mihon `.tachibk`.
 * Downloads, ratings and extension package names do not: the importer reports what arrived
 * rather than inventing package names or claiming downloads travelled.
 *
 * ## Why a hand written protobuf walk and not a dependency
 *
 * The wire format is four cases and {@see ProtoBuffer} is all of them. See that class for why
 * a runtime and a code generator are not worth it to read one file type.
 *
 * ## What has been tested against
 *
 * Initially written against a real Suwayomi written backup (four series, 2,911 chapters,
 * 1,616 read) and then extended and verified against a real Mihon backup (543 series, 132
 * on the shelf, 33,151 chapters, 6,947 history entries across four years). The numbers in
 * {@see TachibkSchema} are measured from both files rather than taken on faith from a
 * published schema.
 */
final class TachibkReader implements BackupReader
{
    private const EARLIEST_PLAUSIBLE_YEAR = 2000;

    private readonly Timestamps $timestamps;

    public function __construct(?Timestamps $timestamps = null)
    {
        $this->timestamps = $timestamps ?? new Timestamps;
    }

    /**
     * Two bytes, and then a walk.
     *
     * The gzip magic on its own would claim every compressed file on the disk, so it is only
     * the first check. What settles it is that the decompressed bytes parse as a protobuf
     * message and carry at least one series shaped entry inside: a length delimited field 1
     * that itself parses and holds a title. That is narrow enough to miss a CBZ, which is
     * also gzip, and wide enough that no reader app has to care.
     *
     * Never throws. This runs against files that are not backups at all, so every path out of
     * it is a boolean and a malformed file is a `false` rather than an exception.
     */
    public function recognises(string $path): bool
    {
        $stream = TachibkStream::open($path);

        if ($stream === null) {
            return false;
        }

        try {
            /*
             * Only top level series records are returned. The file also carries sources,
             * shelves and application state, and none of them can make it a backup, so
             * the walk does not allocate them while looking for the first title.
             */
            foreach ($stream->fields([TachibkSchema::BACKUP_SERIES]) as [$wire, $series]) {
                if ($wire !== ProtoBuffer::WIRE_BYTES || ! is_string($series)) {
                    continue;
                }

                if (ProtoBuffer::text($series, TachibkSchema::SERIES_TITLE) !== null) {
                    return true;
                }
            }

            return false;
        } catch (MalformedProto $e) {
            /*
             * A field over this server's configured ceiling is not a foreign file: the bytes
             * reached the protobuf walk far enough to declare a length. Returning true here
             * lets the read pass walk again and turn the same failure into the cap sentence,
             * while every other malformed payload stays unrecognised.
             */
            return $e->fieldCapExceeded;
        } finally {
            $stream->close();
        }
    }

    public function name(): string
    {
        return 'tachibk';
    }

    /**
     * @throws ImportRefused
     */
    public function read(string $path): ImportedBackup
    {
        $stream = TachibkStream::open($path);

        if ($stream === null) {
            throw new ImportRefused(
                'That file is not a Mihon or Suwayomi backup. It has to be the .tachibk that one '
                .'of those apps writes from its own backup screen.'
            );
        }

        $series = [];
        $names = [];
        $brokenNames = [];
        $categoryOrderToName = [];
        $seriesCategoryOrders = [];
        $total = 0;
        $titled = false;

        try {
            /*
             * One walking pass, where the string reader made two.
             *
             * It called `recognises()` and then decompressed the file again to read it.
             * The stream is opened once, and the title check that makes a file this
             * format travels with the walk that builds the series.
             */
            $wanted = [
                TachibkSchema::BACKUP_SERIES,
                TachibkSchema::BACKUP_CATEGORIES,
                TachibkSchema::BACKUP_BROKEN_SOURCE,
                TachibkSchema::BACKUP_SOURCE,
            ];

            foreach ($stream->fields($wanted) as $number => [$wire, $value]) {
                if ($wire !== ProtoBuffer::WIRE_BYTES || ! is_string($value)) {
                    continue;
                }

                if ($number === TachibkSchema::BACKUP_SOURCE || $number === TachibkSchema::BACKUP_BROKEN_SOURCE) {
                    $id = ProtoBuffer::integer($value, 2);
                    $name = ProtoBuffer::text($value, 1);

                    if ($id !== null && $name !== null) {
                        if ($number === TachibkSchema::BACKUP_SOURCE) {
                            $names[$id] = $name;
                        } else {
                            $brokenNames[$id] = $name;
                        }
                    }

                    continue;
                }

                if ($number === TachibkSchema::BACKUP_CATEGORIES) {
                    $name = ProtoBuffer::text($value, TachibkSchema::CATEGORY_NAME);

                    if ($name !== null) {
                        $order = ProtoBuffer::integer($value, TachibkSchema::CATEGORY_ORDER) ?? 0;
                        $categoryOrderToName[$order] = $name;
                    }

                    continue;
                }

                $total++;

                $title = ProtoBuffer::text($value, TachibkSchema::SERIES_TITLE);
                $url = ProtoBuffer::text($value, TachibkSchema::SERIES_URL);

                if ($title !== null) {
                    $titled = true;
                }

                if ($title === null && $url === null) {
                    continue;
                }

                if (ProtoBuffer::integer($value, TachibkSchema::SERIES_FAVORITE) === 0) {
                    continue;
                }

                $chapters = $this->chapters($value);
                $history = $this->history($value, $chapters['by_url']);
                $categoryOrders = ProtoBuffer::integers($value, TachibkSchema::SERIES_CATEGORY_ORDER);

                if ($categoryOrders !== []) {
                    $seriesCategoryOrders[$total] = $categoryOrders;
                }

                $series[] = new ImportedSeries(
                    /*
                     * There is no local series id in this format to borrow, so this is the position
                     * in the file. It exists only so a caller can hold a reference while inside
                     * this one backup, exactly as it does for the Tachimanga reader, and the
                     * pipeline pairs a series by url and never by this.
                     */
                    backupId: $total,
                    sourceId: ProtoBuffer::integer($value, TachibkSchema::SERIES_SOURCE) ?? 0,
                    url: ImportedSeries::normaliseUrl($url ?? ''),
                    title: $title ?? '',
                    addedAt: $this->plausibleDate(ProtoBuffer::integer($value, TachibkSchema::SERIES_MILLIS)),
                    lastReadAt: $history['last_read_at'],
                    backupResumeChapterId: $history['resume_chapter_id'],
                    chapters: $chapters['chapters'],
                    readingDays: $history['reading_days'],
                );
            }
        } catch (MalformedProto $e) {
            /*
             * Any walk failure refuses the whole file, rather than importing as far as it
             * got. Half a library is worse than none, because it looks like a shelf and is
             * missing read state on everything it dropped.
             */
            throw new ImportRefused($e->getMessage());
        } finally {
            $stream->close();
        }

        /*
         * The same gate `recognises()` applies. Parsing as protobuf is not the same as
         * being this format: a file of title-less records walks cleanly and is something
         * else entirely.
         */
        if (! $titled) {
            throw new ImportRefused(
                'That file is not a Mihon or Suwayomi backup. It has to be the .tachibk that one '
                .'of those apps writes from its own backup screen.'
            );
        }

        return new ImportedBackup(
            format: $this->name(),
            /*
             * This format states no version anywhere. Null says so honestly, where 0 would be
             * a number the file never wrote and the report would print as though it had.
             */
            schemaVersion: null,
            series: new Collection($series),
            categories: $this->categories($categoryOrderToName, $seriesCategoryOrders),
            totalInFile: $total,
            sources: $this->sources($series, $names + $brokenNames),
        );
    }

    /**
     * One series' chapters, carrying across only what can be paired and only what is known.
     *
     * @return array{chapters: Collection<int, ImportedChapter>, by_url: array<string, int>}
     *
     * @throws MalformedProto
     */
    private function chapters(string $series): array
    {
        $chapters = new Collection;
        $byUrl = [];
        $position = 0;

        foreach (ProtoBuffer::messages($series, TachibkSchema::SERIES_CHAPTER) as $chapter) {
            $position++;

            $chapterUrl = ProtoBuffer::text($chapter, TachibkSchema::CHAPTER_URL);

            if ($chapterUrl !== null && ! isset($byUrl[$chapterUrl])) {
                $byUrl[$chapterUrl] = $position;
            }

            $chapters->push(new ImportedChapter(
                backupId: $position,
                number: $this->number($chapter),
                name: ProtoBuffer::text($chapter, TachibkSchema::CHAPTER_NAME),
                isRead: ProtoBuffer::flag($chapter, TachibkSchema::CHAPTER_READ),
                isBookmarked: ProtoBuffer::flag($chapter, TachibkSchema::CHAPTER_BOOKMARK),
                lastPageRead: max(0, ProtoBuffer::integer($chapter, TachibkSchema::CHAPTER_LAST_PAGE_READ) ?? 0),
            ));
        }

        return ['chapters' => $chapters, 'by_url' => $byUrl];
    }

    /**
     * @param  array<string, int>  $chapterIdsByUrl
     * @return array{last_read_at: ?CarbonImmutable, resume_chapter_id: ?int, reading_days: Collection<int, ReadingDay>}
     *
     * @throws MalformedProto
     */
    private function history(string $series, array $chapterIdsByUrl): array
    {
        $lastReadAt = null;
        $resumeChapterId = null;
        /** @var array<string, int> $msByDay */
        $msByDay = [];

        foreach (ProtoBuffer::messages($series, TachibkSchema::SERIES_HISTORY) as $entry) {
            $date = $this->plausibleDate(ProtoBuffer::integer($entry, TachibkSchema::HISTORY_AT));

            if ($date === null) {
                continue;
            }

            if ($lastReadAt === null || $date->greaterThan($lastReadAt)) {
                $lastReadAt = $date;
                $url = ProtoBuffer::text($entry, TachibkSchema::HISTORY_URL);
                $resumeChapterId = $url !== null ? ($chapterIdsByUrl[$url] ?? null) : null;
            }

            $durationMs = ProtoBuffer::integer($entry, TachibkSchema::HISTORY_READ_DURATION) ?? 0;

            if ($durationMs > 0) {
                $dayKey = $date->toDateString();
                $msByDay[$dayKey] = ($msByDay[$dayKey] ?? 0) + $durationMs;
            }
        }

        ksort($msByDay);

        $readingDays = new Collection;

        foreach ($msByDay as $dayKey => $totalMs) {
            $seconds = (int) round($totalMs / 1000);

            if ($seconds <= 0) {
                continue;
            }

            $day = CarbonImmutable::createFromFormat('!Y-m-d', $dayKey, 'UTC');

            if ($day !== null) {
                $readingDays->push(new ReadingDay($day, $seconds));
            }
        }

        return [
            'last_read_at' => $lastReadAt,
            'resume_chapter_id' => $resumeChapterId,
            'reading_days' => $readingDays,
        ];
    }

    /**
     * @param  array<int, string>  $orderToName
     * @param  array<int, list<int>>  $seriesCategoryOrders
     * @return Collection<string, Collection<int, int>>
     */
    private function categories(array $orderToName, array $seriesCategoryOrders): Collection
    {
        if ($orderToName === []) {
            return new Collection;
        }

        /** @var array<string, list<int>> $shelfMembers */
        $shelfMembers = [];

        foreach ($orderToName as $name) {
            $shelfMembers[$name] ??= [];
        }

        foreach ($seriesCategoryOrders as $backupId => $orders) {
            foreach (array_unique($orders) as $order) {
                $name = $orderToName[$order] ?? null;

                if ($name !== null && ! in_array($backupId, $shelfMembers[$name], true)) {
                    $shelfMembers[$name][] = $backupId;
                }
            }
        }

        return (new Collection($shelfMembers))->map(
            /** @param list<int> $members */
            fn (array $members): Collection => new Collection($members),
        );
    }

    private function plausibleDate(?int $value): ?CarbonImmutable
    {
        if ($value === null || $value <= 0) {
            return null;
        }

        $date = $this->timestamps->fromEpochAuto($value);

        if ($date === null || $date->year < self::EARLIEST_PLAUSIBLE_YEAR) {
            return null;
        }

        return $date;
    }

    /**
     * The sources the shelf sits on, largest first, so an install can be driven from it.
     *
     * Only sources with series against them. The file names one source in the sample and has
     * series on it, but the general rule holds: a backup naming every source it has ever seen
     * would install a great deal a reader never asked for.
     *
     * Two values are deliberately empty rather than guessed. `package` is null because this
     * format carries no package name anywhere in the sample, and `obsolete` is false because
     * it carries no obsolescence flag either. False here means "nothing in this backup says
     * this source is gone", which is not the same claim as "this source is alive", and the
     * installer is what turns it into one by asking the server.
     *
     * @param  list<ImportedSeries>  $series
     * @param  array<int, string>  $names
     * @return Collection<int, BackupSource>
     */
    private function sources(array $series, array $names): Collection
    {
        $counts = [];

        foreach ($series as $entry) {
            $counts[$entry->sourceId] = ($counts[$entry->sourceId] ?? 0) + 1;
        }

        arsort($counts);

        $sources = new Collection;

        foreach ($counts as $id => $count) {
            $sources->push(new BackupSource(
                sourceId: $id,
                package: null,
                seriesCount: $count,
                name: $names[$id] ?? null,
            ));
        }

        return $sources;
    }

    /**
     * A chapter number, rounded away from a float the wire format can only approximate.
     *
     * A fixed32 holds seven significant digits, so 700.5 arrives exactly and 1998.1234567 does
     * not. Rounding to three decimals rather than truncating keeps the fraction a reader would
     * recognise, and the pairing the pipeline does is on the whole part anyway.
     */
    private function number(string $chapter): ?float
    {
        $value = ProtoBuffer::single($chapter, TachibkSchema::CHAPTER_NUMBER);

        return $value === null ? null : round($value, 3);
    }
}
