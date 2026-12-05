<?php

namespace Tests\Feature;

use App\Import\BackupReaders;
use App\Import\ImportRefused;
use App\Import\Tachibk\ProtoBuffer;
use App\Import\Tachibk\TachibkReader;
use App\Import\Tachibk\TachibkSchema;
use App\Import\Tachibk\TachibkStream;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsTachibkBackups;
use Tests\TestCase;
use ZipArchive;

/**
 * Reading a `.tachibk`, against a synthetic one built from the same bytes as the real file.
 *
 * ## What this reader is trusted with
 *
 * It runs before anything is validated, on a file from an app this server has never seen, and
 * its output becomes a reader's library. So most of what follows is about three ways a reader
 * like this goes quietly wrong.
 *
 * 1. **A flag that is absent is not a flag that is false, and neither is it true.**
 *    Protobuf omits a false rather than writing zero, so `integer($bytes, 4) !== 0` is true
 *    for every chapter in a backup. That version of this reader reported 2,911 chapters read
 *    out of a file holding 1,616, and every other number it printed stayed correct. One test
 *    here exists only to keep that from coming back.
 * 2. **A source id is past 2^53.** It is also what identifies a series to the server it is
 *    being imported into, so rounding it means matching nothing and reporting series that
 *    cannot be placed with no explanation.
 * 3. **A number that means something on your screen is not automatically the right thing to
 *    import.** Three fields here could each be mapped and each would be wrong. They are
 *    covered by their own tests below.
 *
 * ## The real file is checked elsewhere
 *
 * A reader's own backup does not belong in a test suite, and it is not committed.
 * `.tools/suwayomi/probe-tachibk-read.php` reads it and prints what comes out, and
 * `.tools/suwayomi/probe-tachibk-8.py` decodes the same bytes with an independent parser in
 * another language. Two decoders agreeing on 4 series, 2,911 chapters and 1,616 read is what
 * the numbers in `TachibkSchema` rest on.
 */
class TachibkReaderTest extends TestCase
{
    use BuildsTachibkBackups;

    private ?string $built = null;

    protected function tearDown(): void
    {
        if ($this->built !== null && is_file($this->built)) {
            @unlink($this->built);
        }

        $this->built = null;

        parent::tearDown();
    }

    private function reader(): TachibkReader
    {
        return new TachibkReader;
    }

    public function test_it_recognises_a_backup_and_refuses_everything_else(): void
    {
        $this->built = $this->buildTachibkBackup();

        $this->assertTrue($this->reader()->recognises($this->built), 'a backup should be recognised');

        // A CBZ this server writes is a zip, and a gzipped page image is gzip. Neither is this.
        $cbz = (string) $this->temporaryFile('papyrus-cbz-');
        $zip = new ZipArchive;
        $zip->open($cbz, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('001.jpg', 'not really a jpeg');
        $zip->close();

        $this->assertFalse($this->reader()->recognises($cbz), 'a plain zip is not a backup');
        @unlink($cbz);

        // Gzip on its own is the whole first check, and it is not enough.
        $gzipped = (string) $this->temporaryFile('papyrus-gz-');
        file_put_contents($gzipped, (string) gzencode('compressed, and still not a backup'));

        $this->assertFalse($this->reader()->recognises($gzipped), 'gzip alone is not a backup');
        @unlink($gzipped);

        $this->assertFalse($this->reader()->recognises(__FILE__), 'a php file is not a backup');
        $this->assertFalse($this->reader()->recognises(sys_get_temp_dir().'/no-such-backup.tachibk'));
        $this->assertFalse($this->reader()->recognises(sys_get_temp_dir()));
    }

    /**
     * A field over the configured ceiling is still this format, not a foreign file.
     *
     * The stream refuses the declared length before allocating it. Recognition has to pass
     * that failure through to the read pass rather than reporting "no reader recognises",
     * because the reader did ask to import and the cap is a refusal with words they can act
     * on. A plain gzip or a CBZ is still refused as unrecognised below.
     */
    public function test_an_over_cap_field_is_recognised_and_refused_with_the_cap_sentence(): void
    {
        config(['papyrus.import.max_field_bytes' => 16]);

        $this->declaredSeriesBytes = 64 * 1024 * 1024;
        $this->built = $this->buildTachibkBackup();

        $readers = new BackupReaders([$this->reader()]);

        $this->assertSame(
            'tachibk',
            $readers->for($this->built)->name(),
            'a field over the cap is this format, so the read pass has to run',
        );

        try {
            $this->reader()->read($this->built);
            $this->fail('the cap should refuse the file during the read pass');
        } catch (ImportRefused $e) {
            $this->assertStringContainsString(
                'one field claims a length larger than the 16 B this server reads in a single field',
                $e->getMessage(),
            );
            $this->assertStringContainsString('Nothing has been changed', $e->getMessage());
        }
    }

    /**
     * The cap marker must not turn every malformed gzip into a recognised backup.
     *
     * This is the boundary the marker exists to keep: a gzip whose payload is not protobuf
     * still gets the resolver's "No reader recognises" refusal, not a claim followed by a
     * parse error.
     */
    public function test_a_gzip_that_is_not_a_tachibk_is_still_refused_as_unrecognised(): void
    {
        $this->gzipButNotProtobuf = true;
        $this->built = $this->buildTachibkBackup();

        $readers = new BackupReaders([$this->reader()]);

        try {
            $readers->for($this->built);
            $this->fail('a gzip that is not protobuf must not be claimed');
        } catch (ImportRefused $e) {
            $this->assertStringContainsString('No reader recognises that file', $e->getMessage());
        }
    }

    public function test_a_valid_backup_is_still_recognised_and_read_through_the_resolver(): void
    {
        $this->built = $this->buildTachibkBackup();

        $reader = (new BackupReaders([$this->reader()]))->for($this->built);

        $this->assertSame('tachibk', $reader->name());
        $this->assertSame(2, $reader->read($this->built)->series->count());
    }

    public function test_it_reads_the_library_with_its_read_state(): void
    {
        $this->built = $this->buildTachibkBackup();

        $backup = $this->reader()->read($this->built);
        $summary = $backup->summary();

        $this->assertSame('tachibk', $summary['format']);
        $this->assertSame(2, $summary['library_series']);
        $this->assertSame(2, $summary['series_in_file']);
        $this->assertSame(7, $summary['chapters']);
        $this->assertSame(3, $summary['chapters_read']);

        $naruto = $backup->series->firstWhere('title', 'Naruto');

        $this->assertNotNull($naruto, 'the longer shelf should be found by its title');
        $this->assertSame('/rSmmf', $naruto->url, 'series urls should be normalised to match TachimangaReader');
        $this->assertSame(5, $naruto->chapters->count());
    }

    /**
     * The regression test for the bug this reader actually shipped with.
     *
     * Protobuf leaves out a false rather than writing zero, so a read flag that is absent has
     * to mean not read. Reading it the other way marks every chapter in the file read, and
     * does it while every other number in the same report stays correct.
     */
    public function test_a_chapter_with_no_read_flag_was_not_read(): void
    {
        $this->built = $this->buildTachibkBackup();

        $backup = $this->reader()->read($this->built);

        $naruto = $backup->series->firstWhere('title', 'Naruto');
        $byNumber = $naruto->chapters->keyBy('number');

        $this->assertTrue($byNumber[700.5]->isRead, 'a flagged chapter was read');
        $this->assertTrue($byNumber[699]->isRead, 'a flagged chapter was read');
        $this->assertFalse($byNumber[698]->isRead, 'an unflagged chapter was not read');
        $this->assertFalse($byNumber[686.5]->isRead, 'an unflagged chapter was not read');

        // The whole second shelf is unflagged, so the library total has to be the first shelf's.
        $short = $backup->series->firstWhere('title', 'A Short Shelf');

        $this->assertSame(3, $backup->readChapterCount(), 'only the flagged chapters count');
        $this->assertSame(0, $short->chapters->filter(fn ($c): bool => $c->isRead)->count());
    }

    /**
     * The second flag is a boolean on exactly the read chapters and nothing more.
     *
     * The only file this reader was written against cannot tell what it means, since every
     * read chapter in it also carries the flag. Importing it would put bookmarks on a shelf
     * nobody bookmarked, so it has to be left alone even though it is right there.
     *
     * The fixture makes this harder than the real file does. It drops the real read flag and
     * leaves the history list still naming the same chapters, so the two disagree and the
     * reader has to go on the field Mihon declares rather than whichever list it reaches
     * first. Reading this fixture as three read chapters would be a real mistake, and one a
     * reader could not see.
     */
    public function test_the_second_flag_is_not_imported_as_read_state_or_bookmarks(): void
    {
        $this->withSecondFlagOnly = true;
        $this->built = $this->buildTachibkBackup();

        $backup = $this->reader()->read($this->built);

        $this->assertSame(
            0,
            $backup->readChapterCount(),
            'a flag this reader cannot justify must not become read state',
        );
        $this->assertSame(0, $backup->summary()['chapters_bookmarked']);
        $this->assertSame(
            7,
            $backup->summary()['chapters'],
            'the chapters are all still there, only the state is refused',
        );

        $naruto = $backup->series->firstWhere('title', 'Naruto');

        $this->assertFalse(
            $naruto->chapters->contains(fn ($c): bool => $c->isRead || $c->isBookmarked),
            'no chapter should take any state from the unexplained field',
        );
    }

    /**
     * A listing position is the app's sort order, not the source's, and it outranks the
     * chapter number when the writer pairs a chapter.
     *
     * So this is not a style question. Mapping it would let a sort order override a chapter
     * number that is definitely right, and a source that inserts a chapter would move every
     * read flag after it onto the wrong chapter, with nothing on screen to show it.
     */
    public function test_a_listing_position_is_never_used_as_the_pairing_key(): void
    {
        $this->withPositionOnly = true;
        $this->built = $this->buildTachibkBackup();

        $naruto = $this->reader()->read($this->built)->series->firstWhere('title', 'Naruto');

        $this->assertSame(
            [],
            $naruto->chapters->filter(fn ($c): bool => $c->sourceOrder !== null)->map->sourceOrder->all(),
            'the positional index must not be carried across as a source order',
        );

        // With no number and no name either, there is nothing to pair on and it must say so.
        $this->assertSame(0, $naruto->chapters->filter(fn ($c): bool => $c->isPairable())->count());
    }

    public function test_a_source_id_past_2_53_arrives_unchanged(): void
    {
        $this->built = $this->buildTachibkBackup();

        $backup = $this->reader()->read($this->built);

        $this->assertGreaterThan(
            (int) (2 ** 53),
            $this->largeSourceId,
            'the fixture is only a test of this if its id is past what a double holds',
        );

        $naruto = $backup->series->firstWhere('title', 'Naruto');

        $this->assertSame($this->largeSourceId, $naruto->sourceId);

        $sources = $backup->sources->keyBy('sourceId');

        $this->assertTrue($sources->has($this->largeSourceId), 'the source list keeps the exact id');
        $this->assertSame('Atsumaru', $sources->get($this->largeSourceId)->name);
    }

    public function test_sync_and_fetch_timestamps_are_not_imported_as_reader_dates(): void
    {
        $chapter = $this->bytesField(TachibkSchema::CHAPTER_URL, '/rSmmf/ch-1')
            .$this->bytesField(TachibkSchema::CHAPTER_NAME, 'Chapter 1')
            .$this->varintField(TachibkSchema::CHAPTER_MILLIS, 1_791_653_550_000);

        $series = $this->varintField(TachibkSchema::SERIES_SOURCE, $this->largeSourceId)
            .$this->bytesField(TachibkSchema::SERIES_URL, '/rSmmf')
            .$this->bytesField(TachibkSchema::SERIES_TITLE, 'Sync Timestamp Only')
            .$this->varintField(TachibkSchema::SERIES_SECONDS, 1_791_653_554)
            .$this->bytesField(TachibkSchema::SERIES_CHAPTER, $chapter);

        $this->built = (string) $this->temporaryFile('papyrus-tachibk-sync-ts-');
        TachibkStream::write($this->built, $this->bytesField(TachibkSchema::BACKUP_SERIES, $series));

        $entry = $this->reader()->read($this->built)->series->sole();

        $this->assertNull($entry->addedAt, 'lastModifiedAt (field 106) must not be imported as addedAt');
        $this->assertNull($entry->lastReadAt, 'dateFetch (chapter field 7) must not be imported as lastReadAt');
    }

    public function test_it_reads_added_at_last_read_at_and_resume_pointer_from_backup_fields(): void
    {
        $this->withExporterTimestamps = true;
        $this->built = $this->buildTachibkBackup();

        $naruto = $this->reader()->read($this->built)->series->firstWhere('title', 'Naruto');

        $this->assertNotNull($naruto, 'Naruto should be present in the backup');
        $this->assertNotNull($naruto->addedAt, 'dateAdded in field 13 should populate addedAt');
        $this->assertSame(1791653554, $naruto->addedAt->getTimestamp(), 'addedAt should decode the millisecond epoch');
        $this->assertNotNull($naruto->lastReadAt, 'BackupHistory.lastRead should populate lastReadAt');
        $this->assertSame(1791653562, $naruto->lastReadAt->getTimestamp(), 'lastReadAt should decode the latest history entry');
        $this->assertNotNull($naruto->backupResumeChapterId, 'latest history entry matching a chapter url should set the resume pointer');
    }

    /**
     * A newer writer adds field numbers this server has never heard of, and it must keep
     * reading the ones it does know rather than refusing a file it could mostly understand.
     */
    public function test_unknown_field_numbers_are_skipped_rather_than_failing(): void
    {
        $this->withUnknownFields = true;
        $this->built = $this->buildTachibkBackup();

        $backup = $this->reader()->read($this->built);

        $this->assertSame(2, $backup->series->count());
        $this->assertSame(7, $backup->summary()['chapters']);
        $this->assertSame('Naruto', $backup->series->first()->title);
    }

    /**
     * A series with nothing to show and nothing to match on is skipped, and still counted.
     *
     * Reporting only the survivors would claim the file never held it, which is the one thing
     * a reader comparing a count against their old app would catch.
     */
    public function test_a_series_that_can_neither_be_shown_nor_matched_is_skipped_but_still_counted(): void
    {
        $this->withUnnameableSeries = true;
        $this->built = $this->buildTachibkBackup();

        $backup = $this->reader()->read($this->built);
        $summary = $backup->summary();

        $this->assertSame(2, $summary['library_series'], 'the two real series still arrive');
        $this->assertSame(3, $summary['series_in_file'], 'and the file is reported as holding three');
    }

    /**
     * Parsing as protobuf is not the same as being this format.
     *
     * A file of compressed text is rejected because it will not parse, which is easy and
     * proves less than it looks. This one parses cleanly from end to end, carries entries in
     * exactly the field number a series goes in, and is still not a backup, because none of
     * them has a title. Without the title check a reader would claim it and then import
     * nothing from it, having told the reader their file was recognised.
     */
    public function test_a_backup_whose_series_have_no_titles_is_not_a_backup(): void
    {
        $this->withSeriesLackingTitles = true;
        $this->built = $this->buildTachibkBackup();

        $this->assertFalse($this->reader()->recognises($this->built), 'parses, and is still not this format');

        $this->expectException(ImportRefused::class);

        $this->reader()->read($this->built);
    }

    public function test_reading_something_that_is_not_a_backup_is_refused(): void
    {
        $this->built = $this->buildTachibkBackup();

        $this->expectException(ImportRefused::class);

        $this->reader()->read(__FILE__);
    }

    /**
     * A file cut in the middle of a field is refused whole.
     *
     * Not imported as far as it goes. Half a library is worse than none, because it looks
     * like a shelf and it is missing read state on everything it dropped.
     */
    public function test_a_backup_cut_short_is_refused(): void
    {
        $this->withCutPayload = true;
        $this->built = $this->buildTachibkBackup();

        $this->expectException(ImportRefused::class);

        $this->reader()->read($this->built);
    }

    public function test_a_gzip_that_is_not_protobuf_is_not_a_backup(): void
    {
        $this->gzipButNotProtobuf = true;
        $this->built = $this->buildTachibkBackup();

        $this->assertFalse($this->reader()->recognises($this->built));

        $this->expectException(ImportRefused::class);

        $this->reader()->read($this->built);
    }

    public function test_a_backup_with_a_broken_gzip_body_is_not_a_backup(): void
    {
        $this->withBrokenGzip = true;
        $this->built = $this->buildTachibkBackup();

        $this->assertFalse($this->reader()->recognises($this->built), 'decompression failing is a no');
    }

    /**
     * A number wider than a signed 64 bit integer is refused rather than rounded.
     *
     * Rounding it would turn a source id into a different number that matches no source at
     * all, and the import would report series it cannot place with nothing to explain why.
     */
    public function test_a_number_too_wide_to_hold_exactly_is_refused(): void
    {
        $this->withOversizedNumber = true;
        $this->built = $this->buildTachibkBackup();

        $this->expectException(ImportRefused::class);

        $this->reader()->read($this->built);
    }

    /**
     * A group wire type cannot appear in this format, so one means the file is something else.
     *
     * It is placed after a series the reader accepts, so this also covers the path where a
     * file is recognised and then refused on the full walk rather than half imported.
     */
    public function test_a_group_wire_type_is_refused_rather_than_half_read(): void
    {
        $this->withGroupWireType = true;
        $this->built = $this->buildTachibkBackup();

        $this->expectException(ImportRefused::class);

        $this->reader()->read($this->built);
    }

    /**
     * This format states no version anywhere, and the report has to say that.
     *
     * A 0 would be a number the file never wrote, printed as though this server had recognised
     * a version when it had recognised nothing at all.
     */
    public function test_the_summary_states_no_version_rather_than_inventing_one(): void
    {
        $this->built = $this->buildTachibkBackup();

        $this->assertNull($this->reader()->read($this->built)->summary()['schema_version']);
    }

    public function test_sources_carry_a_name_and_claim_nothing_the_file_does_not_say(): void
    {
        $this->built = $this->buildTachibkBackup();

        $backup = $this->reader()->read($this->built);

        $this->assertCount(2, $backup->sources, 'only the sources with series on them');

        foreach ($backup->sources as $source) {
            $this->assertNull(
                $source->package,
                'this format carries no package name, so none may be invented for an install',
            );
            $this->assertFalse(
                $source->obsolete,
                'nothing in the file says a source is gone, which is not the same as saying it is alive',
            );
            $this->assertNotNull($source->name);
        }

        // Largest shelf first, so an install reads top down.
        $this->assertSame(1, $backup->sources->first()->seriesCount);
    }

    public function test_without_a_source_list_the_series_still_arrive_unnamed(): void
    {
        $this->withoutSourceNames = true;
        $this->built = $this->buildTachibkBackup();

        $backup = $this->reader()->read($this->built);

        $this->assertSame(2, $backup->series->count(), 'a name is not needed to recognise a series');
        $this->assertCount(2, $backup->sources, 'and the sources are still listed for an install');
        $this->assertNull($backup->sources->first()->name);
    }

    /**
     * A decimal chapter number survives the fixed32 the wire format uses for it.
     *
     * Read as an integer it would lose every fractional chapter, and on a source that numbers
     * by volume that is a large part of the shelf pairing with nothing.
     */
    public function test_a_fractional_chapter_number_survives(): void
    {
        $this->built = $this->buildTachibkBackup();

        $naruto = $this->reader()->read($this->built)->series->firstWhere('title', 'Naruto');
        $numbers = $naruto->chapters->map(fn ($c): ?float => $c->number)->all();

        $this->assertContains(700.5, $numbers, 'a fixed32 read the wrong way round reads as zero');
        $this->assertContains(686.5, $numbers);
        $this->assertContains(699.0, $numbers);
    }

    /**
     * @return array<string, array{bytes: string, expected: list<int>}>
     */
    public static function repeatedIntegerEncodingCases(): array
    {
        $encodeVarint = static function (int $v): string {
            $out = '';
            do {
                $b = $v & 0x7F;
                $v >>= 7;
                if ($v !== 0) {
                    $b |= 0x80;
                }
                $out .= chr($b);
            } while ($v !== 0);

            return $out;
        };

        $varint = static fn (int $field, int $value): string => $encodeVarint(($field << 3) | ProtoBuffer::WIRE_VARINT)
            .$encodeVarint($value);

        $packed = static function (int $field, array $values) use ($encodeVarint): string {
            $inner = '';
            foreach ($values as $v) {
                $inner .= $encodeVarint($v);
            }

            return $encodeVarint(($field << 3) | ProtoBuffer::WIRE_BYTES)
                .$encodeVarint(strlen($inner))
                .$inner;
        };

        return [
            'empty message' => [
                'bytes' => '',
                'expected' => [],
            ],
            'unpacked single zero order' => [
                'bytes' => $varint(TachibkSchema::SERIES_CATEGORY_ORDER, 0),
                'expected' => [0],
            ],
            'unpacked multiple orders' => [
                'bytes' => $varint(TachibkSchema::SERIES_CATEGORY_ORDER, 0)
                    .$varint(TachibkSchema::SERIES_CATEGORY_ORDER, 2)
                    .$varint(TachibkSchema::SERIES_CATEGORY_ORDER, 4),
                'expected' => [0, 2, 4],
            ],
            'packed proto3 orders' => [
                'bytes' => $packed(TachibkSchema::SERIES_CATEGORY_ORDER, [1, 4, 150]),
                'expected' => [1, 4, 150],
            ],
            'mixed unpacked and unrelated field' => [
                'bytes' => $varint(1, 999)
                    .$varint(TachibkSchema::SERIES_CATEGORY_ORDER, 3)
                    .$packed(TachibkSchema::SERIES_CATEGORY_ORDER, [5, 6]),
                'expected' => [3, 5, 6],
            ],
        ];
    }

    /**
     * @param  list<int>  $expected
     */
    #[DataProvider('repeatedIntegerEncodingCases')]
    public function test_proto_buffer_reads_both_packed_and_unpacked_repeated_integers(string $bytes, array $expected): void
    {
        $this->assertSame(
            $expected,
            ProtoBuffer::integers($bytes, TachibkSchema::SERIES_CATEGORY_ORDER),
            'repeated varint fields must decode identically whether packed or unpacked',
        );
    }

    /**
     * @return array<string, array{raw: int, expectedTimestamp: ?int}>
     */
    public static function timestampBoundaryCases(): array
    {
        return [
            'zero is omitted' => ['raw' => 0, 'expectedTimestamp' => null],
            '1970 epoch in ms is ignored' => ['raw' => 1_000, 'expectedTimestamp' => null],
            '1999 date in ms is ignored' => ['raw' => 946_684_799_000, 'expectedTimestamp' => null],
            '2024 date in ms is accepted' => ['raw' => 1_718_409_600_000, 'expectedTimestamp' => 1_718_409_600],
            '2024 date in seconds is accepted' => ['raw' => 1_718_409_600, 'expectedTimestamp' => 1_718_409_600],
        ];
    }

    #[DataProvider('timestampBoundaryCases')]
    public function test_date_added_respects_plausible_timestamp_boundaries(int $raw, ?int $expectedTimestamp): void
    {
        $series = $this->varintField(TachibkSchema::SERIES_SOURCE, $this->largeSourceId)
            .$this->bytesField(TachibkSchema::SERIES_URL, '/manga/boundary')
            .$this->bytesField(TachibkSchema::SERIES_TITLE, 'Boundary Test')
            .$this->varintField(TachibkSchema::SERIES_MILLIS, $raw);

        $this->built = (string) $this->temporaryFile('papyrus-tachibk-ts-');
        TachibkStream::write($this->built, $this->bytesField(TachibkSchema::BACKUP_SERIES, $series));

        $entry = $this->reader()->read($this->built)->series->sole();

        $this->assertSame(
            $expectedTimestamp,
            $entry->addedAt?->getTimestamp(),
            'dateAdded should decode valid epochs and ignore zero or pre-2000 values',
        );
    }

    public function test_it_reads_the_clean_mihon_fixture_with_full_parity(): void
    {
        $fixture = base_path('tests/Fixtures/mihon-clean.tachibk');
        $backup = $this->reader()->read($fixture);
        $summary = $backup->summary();

        $this->assertSame('tachibk', $summary['format']);
        $this->assertNull($summary['schema_version'], 'tachibk declares no schema version');
        $this->assertSame(7, $summary['series_in_file'], 'totalInFile includes both library and non-library entries');
        $this->assertSame(5, $summary['library_series'], 'favorite=0 browse-history entries must be excluded from the shelf');
        $this->assertSame(3, $summary['categories'], 'all three SFW shelves should be carried across');
        $this->assertSame(1, $summary['chapters_bookmarked'], 'chapter bookmark flag (field 5) should be read');
        $this->assertSame(5, $summary['series_with_resume'], 'all five library series have history pointing to a chapter');

        $this->assertSame(['Manwa', 'Manga', 'Finished'], $backup->categories->keys()->all());
        $this->assertSame(2, $backup->categories->get('Manwa')->count(), 'Manwa should hold Infinite Mage and Omniscient Reader');
        $this->assertSame(2, $backup->categories->get('Manga')->count(), 'Manga should hold Fire Force and So I am a Spider');
        $this->assertSame(1, $backup->categories->get('Finished')->count(), 'Finished should hold The Greatest Estate Developer');

        $sourcesById = $backup->sources->keyBy('sourceId');
        $this->assertCount(4, $sourcesById, 'all four active sources should be listed');
        $this->assertSame('MangaDex', $sourcesById->get(2499283573021220255)?->name);
        $this->assertSame('Asura Scans', $sourcesById->get(6247824327199706550)?->name);
        $this->assertSame(2, $sourcesById->get(6247824327199706550)?->seriesCount, 'Asura Scans has two library series');
        $this->assertSame('Weeb Central', $sourcesById->get(2131019126180322627)?->name);
        $this->assertSame('Kagane', $sourcesById->get(4024736764982024684)?->name);

        $orv = $backup->series->firstWhere('title', 'Omniscient Reader’s Viewpoint');
        $this->assertNotNull($orv, 'Omniscient Reader should be on the shelf');
        $this->assertStringStartsWith('/', $orv->url, 'leading slash should be added during URL normalisation');
        $this->assertNotNull($orv->addedAt, 'dateAdded should be populated');
        $this->assertNotNull($orv->lastReadAt, 'lastReadAt should be populated from history');
        $this->assertNotNull(
            $orv->chapters->firstWhere('backupId', $orv->backupResumeChapterId),
            'backupResumeChapterId should point to an actual chapter on the series',
        );
        $this->assertNotEmpty($orv->readingDays->all(), 'history readDuration should produce daily reading totals');
        $this->assertGreaterThan(0, $orv->readingDays->sum('seconds'), 'reading days should carry positive seconds');

        $fireForce = $backup->series->firstWhere('title', 'Fire Force');
        $this->assertNotNull($fireForce, 'Fire Force should be on the shelf');
        $this->assertTrue(
            $fireForce->chapters->contains(fn ($c): bool => $c->isBookmarked),
            'Fire Force should carry the bookmarked chapter',
        );
        $this->assertTrue(
            $fireForce->chapters->contains(fn ($c): bool => $c->lastPageRead > 0),
            'Fire Force should carry lastPageRead from field 6',
        );
    }

    public function test_it_reads_the_dirty_mihon_fixture_with_broken_and_missing_sources(): void
    {
        $fixture = base_path('tests/Fixtures/mihon-dirty.tachibk');
        $backup = $this->reader()->read($fixture);
        $summary = $backup->summary();

        $this->assertSame(7, $summary['series_in_file'], 'totalInFile includes both library and non-library entries');
        $this->assertSame(5, $summary['library_series'], 'favorite=0 entries must be excluded from the shelf');
        $this->assertSame(['Future Reads', 'Finished'], $backup->categories->keys()->all());

        $sourcesById = $backup->sources->keyBy('sourceId');
        $this->assertCount(4, $sourcesById, 'all four distinct library sources should appear');
        $this->assertSame('MangaSee', $sourcesById->get(9)?->name);
        $this->assertSame(
            'FlameScans.lol',
            $sourcesById->get(1001157238479601077)?->name,
            'field 100 (BACKUP_BROKEN_SOURCE) should supply fallback source names',
        );
        $this->assertFalse(
            $sourcesById->get(1001157238479601077)->obsolete,
            'broken source in Mihon means uninstalled at export time, not permanently obsolete',
        );
        $this->assertNull(
            $sourcesById->get(982606170401027267)?->name,
            'a source absent from both field 100 and field 101 should have a null name',
        );

        $solo = $backup->series->firstWhere('title', 'Solo Leveling');
        $this->assertNotNull($solo, 'Solo Leveling should still arrive even without a source record');
        $this->assertSame('/comic/71gMd0vF', $solo->url, 'fragment # should be stripped from Comick URLs');

        $yuanZun = $backup->series->firstWhere('title', 'Yuan Zun');
        $this->assertNotNull($yuanZun, 'Yuan Zun should arrive');
        $this->assertSame('/manga/yuan-zun', $yuanZun->url, 'trailing slash should be stripped from FlameScans URLs');
        $this->assertNotEmpty($yuanZun->readingDays->all(), 'Yuan Zun reading duration should still be imported');
    }

    private function varintField(int $field, int $value): string
    {
        return $this->encodeRawVarint(($field << 3) | ProtoBuffer::WIRE_VARINT)
            .$this->encodeRawVarint($value);
    }

    private function bytesField(int $field, string $value): string
    {
        return $this->encodeRawVarint(($field << 3) | ProtoBuffer::WIRE_BYTES)
            .$this->encodeRawVarint(strlen($value))
            .$value;
    }

    private function encodeRawVarint(int $value): string
    {
        $out = '';

        do {
            $byte = $value & 0x7F;
            $value >>= 7;

            if ($value !== 0) {
                $byte |= 0x80;
            }

            $out .= chr($byte);
        } while ($value !== 0);

        return $out;
    }
}
