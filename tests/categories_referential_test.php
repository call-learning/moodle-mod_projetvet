<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_projetvet;

use mod_projetvet\local\importer\fields_json_importer;

/**
 * Tests for the structure of the CPP category referential file.
 *
 * @package    mod_projetvet
 * @category   test
 * @copyright  2026 Laurent David <laurent@call-learning.fr>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(fields_json_importer::class)]
final class categories_referential_test extends \advanced_testcase {
    /**
     * Load the category referential file as a list of entries.
     *
     * @return array
     */
    private function load_referential(): array {
        global $CFG;

        $jsonfile = $CFG->dirroot . '/mod/projetvet/data/categories.json';
        $this->assertFileExists($jsonfile);

        $data = json_decode(file_get_contents($jsonfile), true);
        $this->assertIsArray($data, 'The referential file must contain a JSON list');
        $this->assertNotEmpty($data, 'The referential file must not be empty');

        return $data;
    }

    /**
     * The referential must contain well-formed entries with unique identifiers.
     */
    public function test_referential_entries_are_well_formed(): void {
        $referential = $this->load_referential();

        $uniqueids = [];
        foreach ($referential as $index => $entry) {
            $this->assertArrayHasKey('uniqueid', $entry, "Entry $index is missing uniqueid");
            $this->assertArrayHasKey('type', $entry, "Entry $index is missing type");
            $this->assertArrayHasKey('parent', $entry, "Entry $index is missing parent");
            $this->assertArrayHasKey('name', $entry, "Entry $index is missing name");
            $this->assertArrayHasKey('sortorder', $entry, "Entry $index is missing sortorder");

            $this->assertIsInt($entry['uniqueid'], "Entry $index has a non-integer uniqueid");
            $this->assertContains($entry['type'], ['heading', 'item'], "Entry $index has an invalid type");
            $this->assertIsInt($entry['parent'], "Entry $index has a non-integer parent");
            $this->assertIsInt($entry['sortorder'], "Entry $index has a non-integer sortorder");
            $this->assertNotEmpty($entry['name'], "Entry $index has an empty name");

            $this->assertArrayNotHasKey(
                $entry['uniqueid'],
                $uniqueids,
                "uniqueid {$entry['uniqueid']} is used more than once"
            );
            $uniqueids[$entry['uniqueid']] = $index;
        }
    }

    /**
     * Every item must belong to an existing section, and sections have no parent.
     */
    public function test_parent_references_resolve_to_sections(): void {
        $referential = $this->load_referential();

        $headings = [];
        foreach ($referential as $entry) {
            if ($entry['type'] === 'heading') {
                $headings[$entry['uniqueid']] = $entry;
                $this->assertSame(0, $entry['parent'], "Section {$entry['uniqueid']} must have no parent");
            }
        }

        $this->assertNotEmpty($headings, 'The referential must contain at least one section');

        foreach ($referential as $entry) {
            if ($entry['type'] !== 'item') {
                continue;
            }
            $this->assertArrayHasKey(
                $entry['parent'],
                $headings,
                "Item {$entry['uniqueid']} references the missing section {$entry['parent']}"
            );
        }
    }

    /**
     * Display order must be contiguous per section: 1..N for the sections and for
     * the items of each section.
     */
    public function test_sortorder_is_contiguous_per_section(): void {
        $referential = $this->load_referential();

        $headingorders = [];
        $itemorders = [];
        foreach ($referential as $entry) {
            if ($entry['type'] === 'heading') {
                $headingorders[] = $entry['sortorder'];
            } else {
                $itemorders[$entry['parent']][] = $entry['sortorder'];
            }
        }

        sort($headingorders);
        $expected = range(1, count($headingorders));
        $this->assertSame($expected, $headingorders, 'Section sortorders must be contiguous from 1');

        foreach ($itemorders as $parent => $orders) {
            sort($orders);
            $this->assertSame(
                range(1, count($orders)),
                $orders,
                "Item sortorders of section $parent must be contiguous from 1"
            );
        }
    }
}
