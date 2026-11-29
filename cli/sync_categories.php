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

/**
 * Verify and synchronize the CPP category referential.
 *
 * The referential lives in data/categories.json and is synchronized into the
 * projetvet_field_data lookup table for the "category" and "archive_category"
 * tagselect fields, which feed both the current CPP activities and the
 * re-imported (archived) legacy CPP projects.
 *
 * The check mode is read-only and reports the differences between the file
 * and the database. The sync mode runs the same comparison first, refuses to
 * proceed while an entry exists in the database but not in the referential
 * (unless --force is given), then re-imports the referential and purges the
 * form structure cache.
 *
 * @package    mod_projetvet
 * @copyright  2026 Laurent David <laurent@call-learning.fr>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use mod_projetvet\local\importer\fields_json_importer;
use mod_projetvet\local\persistent\field_data;
use mod_projetvet\local\persistent\form_field;

/**
 * Idnumbers of the tagselect fields that share the category referential.
 *
 * @var string[]
 */
$categoryfieldidnumbers = ['category', 'archive_category'];

// Get CLI options.
[$options, $unrecognized] = cli_get_params(
    [
        'help' => false,
        'check' => false,
        'sync' => false,
        'force' => false,
    ],
    [
        'h' => 'help',
        'c' => 'check',
        's' => 'sync',
        'f' => 'force',
    ]
);

if ($options['help']) {
    echo "Verify and synchronize the CPP category referential.\n\n";
    echo "Options:\n";
    echo "-h, --help    Print this help\n";
    echo "-c, --check   Compare data/categories.json with the database (read-only).\n";
    echo "              Exits 0 when aligned, 1 when they differ.\n";
    echo "              This is the default when no mode is given.\n";
    echo "-s, --sync    Run the check first, then re-import the referential into\n";
    echo "              the database and purge the form structure cache.\n";
    echo "              Refuses to proceed while an entry exists in the database\n";
    echo "              but not in the referential (see --force).\n";
    echo "-f, --force   With --sync, proceed even when database-only entries exist.\n";
    echo "\n";
    echo "Examples:\n";
    echo "# Verify the referential against the database\n";
    echo "php sync_categories.php --check\n";
    echo "\n";
    echo "# Verify, then synchronize\n";
    echo "php sync_categories.php --sync\n";
    exit(0);
}

if (!$options['check'] && !$options['sync']) {
    // Read-only by default.
    $options['check'] = true;
}

/**
 * Load and index the category referential file.
 *
 * @return array Map of uniqueid to referential entry (itemtype, parent, name, sortorder)
 */
function load_category_referential(): array {
    global $CFG;

    $jsonfile = $CFG->dirroot . '/mod/projetvet/data/categories.json';
    if (!file_exists($jsonfile)) {
        echo "ERROR: referential file not found: $jsonfile\n";
        exit(1);
    }

    $data = json_decode(file_get_contents($jsonfile), true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
        echo "ERROR: invalid referential JSON: " . json_last_error_msg() . "\n";
        exit(1);
    }

    $referential = [];
    foreach ($data as $item) {
        $referential[(int) $item['uniqueid']] = [
            'itemtype' => $item['type'],
            'parent' => (int) $item['parent'],
            'name' => $item['name'],
            'sortorder' => (int) $item['sortorder'],
        ];
    }

    return $referential;
}

/**
 * Find the tagselect fields that share the category referential.
 *
 * @return form_field[] Fields indexed by idnumber
 */
function get_category_fields(): array {
    global $categoryfieldidnumbers;

    $fields = [];
    foreach (form_field::get_records(['type' => 'tagselect']) as $field) {
        if (in_array($field->get('idnumber'), $categoryfieldidnumbers, true)) {
            $fields[$field->get('idnumber')] = $field;
        }
    }

    return $fields;
}

/**
 * Compare the referential with one field's synchronized lookup data.
 *
 * @param int $fieldid The form field id
 * @param array $referential Indexed referential entries
 * @return array Report with 'added', 'changed', 'ok' and 'databaseonly' lists
 */
function compare_category_field(int $fieldid, array $referential): array {
    $report = ['added' => [], 'changed' => [], 'ok' => [], 'databaseonly' => []];

    // Plain database records, not persistent objects.
    $dbrecords = field_data::get_field_items($fieldid);
    $dbmap = [];
    foreach ($dbrecords as $record) {
        $dbmap[(int) $record->uniqueid] = $record;
    }

    foreach ($referential as $uniqueid => $item) {
        if (!isset($dbmap[$uniqueid])) {
            $report['added'][] = [
                'uniqueid' => $uniqueid,
                'itemtype' => $item['itemtype'],
                'name' => $item['name'],
            ];
            continue;
        }

        $record = $dbmap[$uniqueid];
        $differences = [];
        if ($record->itemtype !== $item['itemtype']) {
            $differences[] = "type {$record->itemtype} -> {$item['itemtype']}";
        }
        if ($record->name !== $item['name']) {
            $differences[] = "\"{$record->name}\" -> \"{$item['name']}\"";
        }
        if ((int) $record->parent !== $item['parent']) {
            $differences[] = "parent {$record->parent} -> {$item['parent']}";
        }
        if ((int) $record->sortorder !== $item['sortorder']) {
            $differences[] = "sortorder {$record->sortorder} -> {$item['sortorder']}";
        }

        if ($differences) {
            $report['changed'][] = [
                'uniqueid' => $uniqueid,
                'name' => $item['name'],
                'differences' => $differences,
            ];
        } else {
            $report['ok'][] = $uniqueid;
        }
        // The row is accounted for, whatever its differences.
        unset($dbmap[$uniqueid]);
    }

    // The remaining database rows are absent from the referential.
    foreach ($dbmap as $uniqueid => $record) {
        $report['databaseonly'][] = [
            'uniqueid' => $uniqueid,
            'itemtype' => $record->itemtype,
            'name' => $record->name,
        ];
    }

    return $report;
}

/**
 * Compare the referential with every category field.
 *
 * @param array $referential Indexed referential entries
 * @param form_field[] $fields Fields indexed by idnumber
 * @return array Reports indexed by field idnumber
 */
function collect_category_reports(array $referential, array $fields): array {
    $reports = [];
    foreach ($fields as $idnumber => $field) {
        $reports[$idnumber] = compare_category_field($field->get('id'), $referential);
    }

    return $reports;
}

/**
 * Print the comparison report.
 *
 * @param form_field[] $fields Fields indexed by idnumber
 * @param array $reports Reports indexed by field idnumber
 * @return bool True when the referential and the database are aligned
 */
function print_category_comparison(array $fields, array $reports): bool {
    $totals = ['added' => 0, 'changed' => 0, 'ok' => 0, 'databaseonly' => 0];

    echo "=== CPP category referential comparison ===\n\n";

    foreach ($fields as $idnumber => $field) {
        $report = $reports[$idnumber];
        $totals['added'] += count($report['added']);
        $totals['changed'] += count($report['changed']);
        $totals['ok'] += count($report['ok']);
        $totals['databaseonly'] += count($report['databaseonly']);

        echo "Field {$field->get('name')} (idnumber: $idnumber, id: {$field->get('id')})\n";
        foreach ($report['added'] as $entry) {
            echo "  [ADD]       {$entry['uniqueid']} ({$entry['itemtype']}) {$entry['name']}\n";
        }
        foreach ($report['changed'] as $entry) {
            echo "  [CHANGED]   {$entry['uniqueid']} {$entry['name']}: " . implode('; ', $entry['differences']) . "\n";
        }
        foreach ($report['ok'] as $uniqueid) {
            echo "  [OK]        $uniqueid\n";
        }
        foreach ($report['databaseonly'] as $entry) {
            echo "  [DB-ONLY]   {$entry['uniqueid']} ({$entry['itemtype']}) {$entry['name']} " .
                "- present in the database, absent from the referential\n";
        }
        echo "\n";
    }

    echo "Summary: {$totals['added']} to add, {$totals['changed']} to change, {$totals['ok']} unchanged, " .
        "{$totals['databaseonly']} database-only\n";

    return $totals['added'] === 0 && $totals['changed'] === 0 && $totals['databaseonly'] === 0;
}

$referential = load_category_referential();
$fields = get_category_fields();

if (empty($fields)) {
    echo "ERROR: no 'category' or 'archive_category' tagselect field found.\n";
    echo "Have the form sets been imported (see cli/import_forms.php)?\n";
    exit(1);
}

// The check is always run first: in check-only mode it is the whole operation,
// in sync mode it is the safety gate.
$reports = collect_category_reports($referential, $fields);
if (print_category_comparison($fields, $reports)) {
    echo "The referential and the database are aligned.\n";
    if ($options['sync']) {
        echo "Nothing to synchronize.\n";
    }
    exit(0);
}

if (!$options['sync']) {
    echo "The referential and the database differ.\n";
    echo "Run with --sync to apply the referential (after reviewing this report).\n";
    exit(1);
}

// Safety gate: refuse to remove database-only entries without an explicit override.
$databaseonly = 0;
foreach ($reports as $report) {
    $databaseonly += count($report['databaseonly']);
}
if ($databaseonly > 0 && !$options['force']) {
    echo "\nRefusing to synchronize: $databaseonly database-only " .
        "entr" . ($databaseonly > 1 ? 'ies' : 'y') .
        " would be removed. Add them to data/categories.json, or re-run with --force.\n";
    exit(1);
}
if ($databaseonly > 0) {
    echo "\nWARNING: --force given, $databaseonly database-only entr" .
        ($databaseonly > 1 ? 'ies will be removed.' : 'y will be removed.') . "\n";
}

echo "Synchronizing the referential into the database...\n";
$count = fields_json_importer::import_field_lookup_data();
echo "  Imported $count field data records (all tagselect lookup data is re-imported\n";
echo "  from its referential file, idempotently)\n";
\cache::make('mod_projetvet', 'activitystructures')->purge();
echo "  Purged the mod_projetvet/activitystructures cache\n";

// Re-verify after the synchronization.
echo "\nRe-verifying...\n";
$reports = collect_category_reports($referential, $fields);
if (print_category_comparison($fields, $reports)) {
    echo "Synchronization complete: the referential and the database are aligned.\n";
    exit(0);
}

echo "ERROR: the referential and the database still differ after synchronization.\n";
exit(1);
