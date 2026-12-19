<?php

declare(strict_types=1);

namespace Kanboard\Plugin\TimeInvoice\Model;

use Closure;
use DomainException;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Core\Controller\AccessForbiddenException;

/**
 * The MCP invoice tools. McpServer has already authenticated a named token.
 *
 * Every total comes from InvoiceDrafts::snapshot(), which the invoice pages use. The tools stop at a
 * draft: issuing, marking paid and deleting have no undo and stay with a person.
 */
final class McpInvoices extends Base
{
    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 200;
    private const MAX_TEXT = 200;
    /** Tool word => stored status. */
    private const STATUSES = ['draft' => 'draft', 'issued' => 'sent', 'paid' => 'paid'];

    public function listInvoices(array $args): array
    {
        $projects = $this->drafts()->accessibleProjectIds($this->caller());
        if (isset($args['project_id'])) {
            $projects = [$this->readable($args)];
        }
        $status = $args['status'] ?? null;
        if ($status !== null && ! isset(self::STATUSES[$status])) {
            throw new InvalidArgumentException('status must be one of ' . implode(', ', array_keys(self::STATUSES)) . '.');
        }
        [$limit, $offset] = self::paging($args);

        $records = $this->invoiceModel->page($projects, $status === null ? null : self::STATUSES[$status], $limit + 1, $offset);

        return [
            'invoices'    => array_map(self::summary(...), array_slice($records, 0, $limit)),
            'outstanding' => array_map(
                static fn (array $sum): array => ['currency' => $sum['currency'], 'total' => $sum['total'], 'invoices' => $sum['invoices']],
                $this->invoiceModel->outstandingByCurrency($projects),
            ),
            'next_offset' => count($records) > $limit ? $offset + $limit : null,
        ];
    }

    public function showInvoice(array $args): array
    {
        $project = $this->readable($args);
        $paging = self::paging($args);
        $record = $this->record($project, $args);

        return $this->details($record, $this->billable(fn (): array => $this->drafts()->snapshotOf($record, $this->caller())), $paging);
    }

    public function previewInvoice(array $args): array
    {
        $project = $this->readable($args);
        $draft = $this->overlay($this->startingDraft($project), $args);
        $snapshot = $this->billable(fn (): array => $this->drafts()->snapshot($draft, $this->caller()));

        return self::figures($snapshot) + [
            'billed_user' => $this->person($this->caller()),
            'unbilled'    => $this->unbilled($draft, $this->caller()),
        ];
    }

    public function createDraft(array $args): array
    {
        $project = $this->writable($args);

        return $this->save($this->overlay($this->startingDraft($project), $args));
    }

    public function updateDraft(array $args): array
    {
        $project = $this->writable($args);
        $record = $this->record($project, $args);
        if (! InvoiceModel::isEditable($record)) {
            throw new InvalidArgumentException('Only draft invoices can be edited.');
        }

        // createDraft() replaces the whole record, so the stored fields go back in with it.
        return $this->save($this->overlay($record, $args));
    }

    /** Computes the draft before storing it: one that cannot be billed is never saved. */
    private function save(array $draft): array
    {
        $caller = $this->caller();
        $snapshot = $this->billable(fn (): array => $this->drafts()->snapshot(['issue_date' => date('Y-m-d')] + $draft, $caller));
        try {
            $id = $this->invoiceModel->createDraft($draft['project_id'], $caller, $draft);
        } catch (DomainException $error) {
            throw new InvalidArgumentException('Only draft invoices can be edited.', 0, $error);
        }
        $record = $this->invoiceModel->load($draft['project_id'], $id);
        $reply = $this->details($record, ['status' => 'draft', 'number' => null] + $snapshot, [self::DEFAULT_LIMIT, 0]);

        return $reply + ['approve_url' => $reply['url'], 'warnings' => self::warnings($reply)];
    }

    /** A new draft with the values the invoice form would be filled with. */
    private function startingDraft(int $project): array
    {
        $defaults = $this->drafts()->prefill($project);

        return [
            'project_id'  => $project,
            'range'       => [],
            'granularity' => 'task',
            'rate'        => (float) ($defaults['rate'] ?? 0),
            'tax_enabled' => ! empty($defaults['tax_enabled']),
            'tax_rate'    => (float) ($defaults['tax_rate'] ?? 0),
            'client'      => $defaults['client'] ?? [],
            'terms_days'  => (int) ($defaults['terms_days'] ?? 30),
            'notes'       => '',
        ];
    }

    /** The draft with the given arguments on top, checked by the rules the form uses. */
    private function overlay(array $draft, array $args): array
    {
        foreach (['start_date' => 'start', 'end_date' => 'end'] as $argument => $key) {
            if (array_key_exists($argument, $args)) {
                $draft['range'][$key] = $args[$argument];
            }
        }
        foreach (['client_name' => 'name', 'client_address' => 'address', 'client_email' => 'email'] as $argument => $key) {
            if (array_key_exists($argument, $args)) {
                $draft['client'][$key] = $args[$argument];
            }
        }
        foreach (['group_by' => 'granularity', 'tax_enabled' => 'tax_enabled', 'terms_days' => 'terms_days', 'notes' => 'notes'] as $argument => $key) {
            if (array_key_exists($argument, $args)) {
                $draft[$key] = $args[$argument];
            }
        }
        foreach (['rate', 'tax_rate'] as $key) {
            if (array_key_exists($key, $args)) {
                $draft[$key] = (float) $args[$key];
            }
        }
        $this->drafts()->validate($draft);

        return $draft;
    }

    /** Runs a time report and explains the one refusal a person can act on. */
    private function billable(Closure $snapshot): array
    {
        try {
            return $snapshot();
        } catch (AccessForbiddenException $error) {
            throw new InvalidArgumentException('The person this draft bills can no longer open the project.', 0, $error);
        }
    }

    private static function summary(array $record): array
    {
        $draft = ($record['status'] ?? 'draft') === 'draft';

        return [
            'invoice_id'  => $record['id'],
            'project_id'  => (int) $record['project_id'],
            'number'      => $record['number'] ?? null,
            'status'      => array_search($record['status'] ?? 'draft', self::STATUSES, true),
            'range'       => $record['range'] ?? null,
            'issue_date'  => $draft ? null : ($record['issue_date'] ?? null),
            'due_date'    => $draft ? null : ($record['due_date'] ?? null),
            'client_name' => self::text($record['client']['name'] ?? ''),
            // A draft has no total until its hours are read. Use show.
            'currency'    => $draft ? null : self::currency($record),
            'total'       => $draft ? null : (float) ($record['total'] ?? 0),
        ];
    }

    private function details(array $record, array $snapshot, array $paging): array
    {
        [$limit, $offset] = $paging;
        $project = (int) $record['project_id'];
        $items = $snapshot['line_items'] ?? [];
        $owner = (int) ($record['user_id'] ?? 0);

        return [
            'invoice_id' => $record['id'],
            'project_id' => $project,
            'number'     => $snapshot['number'] ?? null,
            'status'     => array_search($snapshot['status'], self::STATUSES, true),
            'range'      => $snapshot['range'] ?? null,
            'issue_date' => $snapshot['issue_date'] ?? null,
            'due_date'   => $snapshot['due_date'] ?? null,
            'client'     => [
                'name'    => self::text($snapshot['client']['name'] ?? ''),
                'address' => self::text($snapshot['client']['address'] ?? '', 1000),
                'email'   => self::text($snapshot['client']['email'] ?? '', 254),
            ],
            'rate'       => (float) ($snapshot['rate'] ?? 0),
            'group_by'   => $snapshot['granularity'] ?? 'task',
            'line_items' => array_map(static fn (array $item): array => [
                'label' => self::text($item['label']), 'hours' => round((float) $item['hours'], 2), 'amount' => (float) $item['amount'],
            ], array_slice($items, $offset, $limit)),
            'next_offset' => count($items) > $offset + $limit ? $offset + $limit : null,
        ] + self::figures($snapshot) + [
            'notes'       => self::text($snapshot['notes'] ?? '', 5000),
            'billed_user' => $this->person($owner),
            'unbilled'    => $this->unbilled($snapshot + ['project_id' => $project], $owner),
            'url'         => $this->url('show', $project, $record['id']),
            'pdf_url'     => $this->url('pdf', $project, $record['id']),
        ];
    }

    /** The numbers on the invoice page. They cover every line item, whatever page was asked for. */
    private static function figures(array $snapshot): array
    {
        $totals = InvoiceDrafts::totals($snapshot);

        return [
            'hours'      => $totals['hours'],
            'line_count' => $totals['line_count'],
            'subtotal'   => $totals['subtotal'],
            'tax'        => [
                'enabled' => ! empty($snapshot['tax']['enabled']),
                'rate'    => (float) ($snapshot['tax']['rate'] ?? 0),
                'amount'  => $totals['tax'],
            ],
            'total'      => $totals['total'],
            'currency'   => self::currency($snapshot),
        ];
    }

    /** @return ?array{people: ?int, hours: ?float} null when nobody is left out; null figures when the caller may not see them */
    private function unbilled(array $draft, int $billedUser): ?array
    {
        $range = $draft['range'] ?? [];
        if (! isset($range['start'], $range['end'])) {
            return null;
        }
        $left = $this->drafts()->unbilledParticipants((int) $draft['project_id'], $range['start'], $range['end'], $this->caller(), $billedUser);
        if (! $left['visible']) {
            return null;
        }

        return $left['specific'] ? ['people' => $left['people'], 'hours' => $left['hours']] : ['people' => null, 'hours' => null];
    }

    /** @return list<string> what a person should look at before issuing the draft */
    private static function warnings(array $reply): array
    {
        $warnings = [];
        if ($reply['hours'] <= 0) {
            $warnings[] = "No hours by {$reply['billed_user']['name']} in this range. A draft bills only the person who created it.";
        }
        if ($reply['rate'] <= 0) {
            $warnings[] = 'The hourly rate is 0.';
        }
        if (trim($reply['client']['name']) === '') {
            $warnings[] = 'No client name is set.';
        }
        if ($reply['unbilled'] !== null) {
            $warnings[] = $reply['unbilled']['people'] === null
                ? 'Other people may have hours in this range. This invoice does not bill them.'
                : sprintf('This invoice does not bill %.2f hours by %d other people in this range.', $reply['unbilled']['hours'], $reply['unbilled']['people']);
        }

        return $warnings;
    }

    private function record(int $project, array $args): array
    {
        return $this->invoiceModel->load($project, $args['invoice_id'])
            ?? throw new InvalidArgumentException('No invoice with this id in this project.');
    }

    /** The caller's id. Dates and days follow the caller's timezone, as on the pages. */
    private function caller(): int
    {
        $user = (int) $this->userSession->getId();
        if ($user < 1) {
            throw new AccessDeniedException();
        }
        $this->timezoneModel->setCurrentTimezone();

        return $user;
    }

    private function readable(array $args): int
    {
        if (! in_array($args['project_id'], $this->drafts()->accessibleProjectIds($this->caller()), true)) {
            throw new AccessDeniedException();
        }

        return $args['project_id'];
    }

    private function writable(array $args): int
    {
        if (! $this->drafts()->canWriteInvoices($args['project_id'], $this->caller())) {
            throw new AccessDeniedException();
        }

        return $args['project_id'];
    }

    private function person(int $id): array
    {
        $user = $this->userModel->getById($id) ?: [];

        return ['user_id' => $id, 'name' => self::text(($user['name'] ?? '') ?: ($user['username'] ?? "#$id"))];
    }

    private function url(string $action, int $project, string $id): string
    {
        return $this->helper->url->to('InvoiceController', $action, ['plugin' => 'TimeInvoice', 'project_id' => $project, 'id' => $id], '', true);
    }

    private function drafts(): InvoiceDrafts
    {
        return new InvoiceDrafts($this->container);
    }

    /** @return array{0: int, 1: int} */
    private static function paging(array $args): array
    {
        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('limit must be from 1 to ' . self::MAX_LIMIT . '.');
        }
        $offset = $args['offset'] ?? 0;
        if ($offset < 0) {
            throw new InvalidArgumentException('offset must be 0 or more.');
        }

        return [$limit, $offset];
    }

    private static function currency(array $record): string
    {
        return self::text($record['currency']['code'] ?? 'USD', 10);
    }

    private static function text(string $text, int $max = self::MAX_TEXT): string
    {
        return mb_substr($text, 0, $max);
    }
}
