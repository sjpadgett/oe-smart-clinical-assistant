<?php

/**
 * The Briefing tab: what changed in the period, and what still needs attention.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/sjpadgett/oe-smart-clinical-assistant
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalAssistant;

use DateTimeImmutable;
use DateTimeZone;

final class BriefingTab
{
    private const ACTIVE = ['active', 'recurrence', 'relapse', ''];

    private function __construct(
        private readonly Chart $chart,
        private readonly Launch $launch,
        private readonly Period $period,
        private readonly DateTimeImmutable $now,
    ) {
    }

    public static function render(Chart $chart, Launch $launch, Period $period, DateTimeImmutable $now, int $referralDays): string
    {
        $tab = new self($chart, $launch, $period, $now);

        return '<h1>Briefing</h1>' . $tab->periodBar() . $tab->encounter() . $tab->review($referralDays)
            . $tab->problems() . $tab->medications() . $tab->allergies() . $tab->labs() . $tab->vitals()
            . $tab->open() . $tab->questionnaires();
    }

    private function periodBar(): string
    {
        $links = '';
        foreach (Period::CHOICES as $key => $label) {
            $links .= '<a href="index.php?' . h(http_build_query(['lid' => $this->launch->id, 'tab' => 'briefing', 'period' => $key])) . '"'
                . ((string)$key === $this->period->choice ? ' aria-current="true"' : '') . '>' . h($label) . '</a>';
        }
        $from = (new DateTimeImmutable('@' . $this->period->start))->setTimezone(new DateTimeZone(Config::timezone()))->format('Y-m-d');
        $html = '<div class="choices">' . $links . '<form method="get" action="index.php"><input type="hidden" name="lid" value="' . h($this->launch->id) . '">'
            . '<input type="hidden" name="tab" value="briefing"><input type="hidden" name="period" value="custom">'
            . '<label>From <input type="date" name="from" value="' . h($from) . '" max="' . h($this->now->format('Y-m-d')) . '" required></label>'
            . '<button type="submit">Show</button></form></div>'
            . '<p>Changes from <strong>' . h($from) . '</strong> to now.</p>';
        if ($this->period->note !== '') {
            $html .= '<p class="notice">' . h($this->period->note) . '</p>';
        }
        $since = ($this->chart->sections['labs'] ?? null)?->since;
        if ($since !== null && $from < $since) {
            $html .= '<p class="notice">Lab results and vital signs are loaded only from ' . h($since) . '. For older ones, use Load all dates in Results.</p>';
        }

        return $html;
    }

    private function encounter(): string
    {
        $last = $this->period->lastEncounter;
        $section = $this->section('encounters');

        return '<h2>Last encounter</h2>' . $this->warning($section) . ($last === null
            ? '<p>' . h($section->isComplete() ? 'No earlier encounter is recorded.' : $section->emptyText()) . '</p>'
            : '<p><strong>' . h($last->date) . '</strong> ' . h($last->name) . ($last->detail === '' ? '' : ': ' . h($last->detail)) . ' '
                . $this->link($last->recordId) . '</p>');
    }

    private function review(int $referralDays): string
    {
        $items = ReviewRules::items($this->chart, $this->period, $this->now, $referralDays);
        $rows = '';
        foreach ($items as $item) {
            $rows .= '<tr><td><span class="level ' . h(strtolower($item->level)) . '">' . h($item->level) . '</span></td>'
                . '<td>' . h($item->text) . '<span class="type">' . h($item->rule) . '</span></td><td>' . h($item->date) . '</td>'
                . '<td>' . ($item->recordId === null ? '' : $this->link($item->recordId)) . '</td></tr>';
        }
        $html = '<h2>Items to review</h2>' . ($rows !== ''
            ? View::table(['Level', 'Item', 'Date', 'Record'], $rows)
            : '<p>The rules raised nothing. They check only flagged labs in the period, open referrals, overdue tasks and missing data.</p>');
        foreach (ReviewRules::unchecked($this->chart) as $note) {
            $html .= '<p class="notice">' . h($note) . '</p>';
        }

        return $html;
    }

    private function problems(): string
    {
        $active = [];
        $diagnoses = 0;
        $inactive = [];
        foreach (Entry::all($this->chart, 'conditions') as $entry) {
            if (!in_array($entry->status, self::ACTIVE, true)) {
                $inactive[] = $entry;
            } elseif ($this->isEncounterDiagnosis($entry->recordId)) {
                $diagnoses++;
            } else {
                $active[] = $entry;
            }
        }

        return '<h2>Active problems</h2>' . $this->warning($this->section('conditions'))
            . $this->entries($active, 'conditions', 'Recorded', $this->isNew(...))
            . ($diagnoses === 0 ? '' : '<p>' . $diagnoses . ' encounter diagnosis record(s) are not in this list. See the Timeline.</p>')
            . $this->folded($inactive, 'not active', 'Recorded');
    }

    private function medications(): string
    {
        $active = [];
        $ending = [];
        $inactive = [];
        foreach (Entry::all($this->chart, 'medications') as $entry) {
            if ($entry->status === 'completed') {
                $ending[] = $entry;
            } elseif (in_array($entry->status, ['active', 'on-hold', 'draft', 'unknown', ''], true) || (!$entry->isVoid() && $entry->isUpdatedSince($this->period->start))) {
                $active[] = $entry;
            } else {
                $inactive[] = $entry;
            }
        }
        $mark = function (Entry $entry): string {
            if ($entry->isSince($this->period->start)) {
                return 'new';
            }
            if (!$entry->isUpdatedSince($this->period->start)) {
                return '';
            }

            return $entry->status === 'stopped' ? 'stopped' : 'record modified';
        };

        return '<h2>Medications</h2>' . $this->warning($this->section('medications'))
            . $this->entries($active, 'medications', 'Added', $mark, $ending !== [] || $inactive !== [] ? 'None marked active' : null)
            . ($ending === [] ? '' : '<h3>Has an end date, may still be in use</h3><p>OpenEMR calls a medication completed when it has any end date, even a '
                . 'future one, and does not send the date. Check the chart.</p>' . $this->entries($ending, 'medications', 'Added', $mark))
            . $this->folded($inactive, 'not active', 'Added');
    }

    private function allergies(): string
    {
        $active = [];
        $inactive = [];
        foreach (Entry::all($this->chart, 'allergies') as $entry) {
            if (in_array($entry->status, self::ACTIVE, true)) {
                $active[] = $entry;
            } else {
                $inactive[] = $entry;
            }
        }
        $section = $this->section('allergies');

        return '<h2>Allergies</h2>' . $this->warning($section) . $this->entries($active, 'allergies', null, static fn(Entry $entry): string => '')
            . ($section->isComplete() && $section->records === [] ? '<p>OpenEMR doesn\'t send whether "no known allergies" was confirmed. Check the chart.</p>' : '')
            . $this->folded($inactive, 'not active', null);
    }

    private function labs(): string
    {
        $section = $this->section('labs');
        $readings = array_filter(ReviewRules::readings($this->chart), fn(Reading $reading): bool => $reading->time !== null && $reading->time >= $this->period->start);
        $rank = static fn(Reading $reading): int => $reading->isCritical() ? 0 : ($reading->isFlagged() ? 1 : 2);
        usort($readings, static fn(Reading $a, Reading $b): int => [$rank($a), $b->time] <=> [$rank($b), $a->time]);
        $rows = '';
        foreach ($readings as $reading) {
            $rows .= '<tr' . ($reading->isVoid() ? ' class="void"' : '') . '><td>' . h($reading->name) . '</td><td>' . h($reading->shown()) . '</td>'
                . '<td>' . ResultsTab::flag($reading) . '</td>'
                . '<td>' . h(Fhir::first($reading->status, 'not sent')) . '</td><td>' . h($reading->date) . '</td><td>' . $this->link($reading->recordId) . '</td></tr>';
        }

        return '<h2>Lab results in the period</h2>' . $this->warning($section) . ($rows !== ''
            ? View::table(['Test', 'Value', 'Flag', 'Status', 'Reported', 'Record'], $rows)
            : '<p>' . h($section->isComplete() ? 'None dated in the period' : $section->emptyText()) . '</p>');
    }

    private function vitals(): string
    {
        $section = $this->section('vitals');
        $rows = '';
        foreach (Trend::all($section->records, true) as $trend) {
            $latest = $trend->latest();
            if ($latest->value === '' || $latest->isVoid()) {
                continue;
            }
            $rows .= '<tr><td>' . h($latest->name) . '</td><td>' . h($latest->shown()) . ' ' . ResultsTab::flag($latest) . '</td>'
                . '<td>' . h($trend->change() ?? '') . '</td>'
                . '<td>' . h($latest->date !== '' ? $latest->date : 'Date not recorded') . '</td><td>' . $this->link($latest->recordId) . '</td></tr>';
        }

        return '<h2>Latest vital signs</h2>' . $this->warning($section) . ($rows !== ''
            ? View::table(['Vital sign', 'Latest', 'Change', 'Date', 'Record'], $rows)
            : '<p>' . h($section->records === [] ? $section->emptyText() : 'No values recorded in the vital signs that loaded.') . '</p>');
    }

    private function open(): string
    {
        $referrals = array_values(array_filter(
            Entry::all($this->chart, 'referrals'),
            static fn(Entry $entry): bool => !in_array($entry->status, ['completed', 'revoked', 'entered-in-error'], true)
        ));
        $tasks = array_values(array_filter(
            Entry::all($this->chart, 'tasks'),
            static fn(Entry $entry): bool => !in_array($entry->status, ReviewRules::TASK_DONE, true)
        ));

        return '<h2>Open referrals</h2>' . $this->warning($this->section('referrals')) . $this->entries($referrals, 'referrals', 'Referred', $this->isNew(...), 'None open')
            . '<h2>Open tasks</h2>' . $this->warning($this->section('tasks')) . $this->entries($tasks, 'tasks', 'Created', $this->isNew(...), 'None open');
    }

    private function questionnaires(): string
    {
        $done = array_values(array_filter(
            Entry::all($this->chart, 'questionnaires'),
            fn(Entry $entry): bool => $entry->isSince($this->period->start) && in_array($entry->status, ['completed', 'amended'], true)
        ));

        return '<h2>Questionnaires completed in the period</h2>' . $this->warning($this->section('questionnaires'))
            . $this->entries($done, 'questionnaires', 'Date', static fn(Entry $entry): string => '', 'None dated in the period');
    }

    private function section(string $key): Section
    {
        return $this->chart->sections[$key] ?? new Section(LoadStatus::Failed);
    }

    private function warning(Section $section): string
    {
        return $section->isComplete() ? '' : '<p class="notice" role="alert">' . h(implode(' ', [$section->status->label() . '.', ...$section->problems])) . '</p>';
    }

    private function isNew(Entry $entry): string
    {
        return $entry->isSince($this->period->start) ? 'new' : '';
    }

    private function isEncounterDiagnosis(string $id): bool
    {
        foreach ($this->section('conditions')->records as $record) {
            if (($record['id'] ?? null) === $id) {
                return array_filter(Fhir::items($record, 'category'), static fn(array $category): bool => Fhir::code($category) === 'encounter-diagnosis') !== [];
            }
        }

        return false;
    }

    /**
     * @param list<Entry> $entries
     * @param string|null $dated the date column's heading, or null when the records have no date
     * @param callable(Entry): string $mark
     * @param string|null $none what to say when the section loaded but nothing in it belongs in this list
     */
    private function entries(array $entries, string $source, ?string $dated, callable $mark, ?string $none = null): string
    {
        if ($entries === []) {
            $section = $this->section($source);

            return '<p>' . h($section->isComplete() && $section->records !== [] ? ($none ?? 'None active') : $section->emptyText()) . '</p>';
        }
        $rows = '';
        foreach ($entries as $entry) {
            $label = $mark($entry);
            $rows .= '<tr' . ($entry->isVoid() ? ' class="void"' : '') . '><td>' . h($entry->name) . ($label === '' ? '' : ' <span class="mark">' . h($label) . '</span>')
                . ($entry->detail === '' ? '' : '<span class="type">' . h($entry->detail) . '</span>') . '</td>'
                . '<td>' . h($entry->status !== '' ? $entry->status : 'not sent') . '</td>'
                . ($dated === null ? '' : '<td>' . h($entry->date !== '' ? $entry->date : 'Date not recorded') . '</td>') . '<td>' . $this->link($entry->recordId) . '</td></tr>';
        }

        return View::table(['Name', 'Status', ...($dated === null ? [] : [$dated]), 'Record'], $rows);
    }

    /** @param list<Entry> $entries */
    private function folded(array $entries, string $what, ?string $dated): string
    {
        return $entries === [] ? '' : '<details><summary>' . count($entries) . ' ' . h($what) . '</summary>'
            . $this->entries($entries, $entries[0]->source, $dated, static fn(Entry $entry): string => '') . '</details>';
    }

    private function link(string $id): string
    {
        return View::sourceLink($this->launch, $id);
    }
}
