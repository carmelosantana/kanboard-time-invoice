<?php

require_once 'tests/units/Base.php';
require_once __DIR__ . '/InvoiceSchemaHelper.php';
require_once __DIR__ . '/InvoiceFixture.php';

use JsonRPC\Exception\AccessDeniedException;
use KanboardTests\units\Base;
use Kanboard\Plugin\TimeInvoice\Controller\InvoiceController;
use Kanboard\Plugin\TimeInvoice\Model\McpInvoices;

/** The MCP invoice tools. Clients pay these totals, so they must be the web page's totals. */
class McpInvoicesTest extends Base
{
    use InvoiceFixture;

    private const RANGE = ['start_date' => '2026-03-01', 'end_date' => '2026-03-31'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->invoiceFixture();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    private function call(string $handler, array $args = []): array
    {
        return (new McpInvoices($this->container))->$handler($args);
    }

    private function create(array $args = []): array
    {
        return $this->call('createDraft', $args + ['project_id' => $this->projectId] + self::RANGE);
    }

    private function show(string $id, array $args = []): array
    {
        return $this->call('showInvoice', $args + ['project_id' => $this->projectId, 'invoice_id' => $id]);
    }

    private function update(string $id, array $args = []): array
    {
        return $this->call('updateDraft', $args + ['project_id' => $this->projectId, 'invoice_id' => $id]);
    }

    /** Issue as a person does on the page. */
    private function issue(string $id): array
    {
        $record = $this->container['invoiceModel']->load($this->projectId, $id);
        $record['issue_date'] = '2026-04-01';

        return $this->container['invoiceModel']->send($this->projectId, $id, $this->drafts()->snapshot($record, $this->manager));
    }

    private function assertDenied(callable $call): void
    {
        try {
            $call();
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('The call was allowed');
    }

    private function assertInvalid(callable $call, string $contains): void
    {
        try {
            $call();
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsStringIgnoringCase($contains, $error->getMessage());
            return;
        }
        $this->fail('The call was accepted');
    }

    private function invoiceRows(): array
    {
        return $this->container['db']->table('timeinvoice_invoices')->asc('id')->findAll();
    }

    // ── The web page's totals ────────────────────────────────────────────────

    /** Catches: different defaults, rounding, tax or hours between the form, preview, create and show. */
    public function testPreviewCreateAndShowEqualTheWebTotals(): void
    {
        $this->projectDefaults(['rate' => 95.5, 'currency' => ['code' => 'EUR', 'symbol' => '€']]);
        foreach (['task', 'day', 'week', 'total'] as $group) {
            $web = $this->post(new InvoiceController($this->container), 'previewTotals', [
                'project_id' => (string) $this->projectId, 'granularity' => $group, 'rate' => '95.5', 'tax_enabled' => '1', 'tax_rate' => '8.875',
            ] + self::RANGE)->json;
            // 1.5 h = 143.25, 2.333333 h = 222.83, tax 32.49
            $this->assertSame([3.83, 366.08, 32.49, 398.57], [$web['hours'], $web['subtotal'], $web['tax'], $web['total']]);

            $preview = $this->call('previewInvoice', ['project_id' => $this->projectId, 'group_by' => $group] + self::RANGE);
            $created = $this->create(['group_by' => $group]);
            $shown = $this->show($created['invoice_id']);
            foreach ([$preview, $created, $shown] as $reply) {
                $this->assertSame([$web['hours'], $web['line_count'], $web['subtotal'], $web['total']], [$reply['hours'], $reply['line_count'], $reply['subtotal'], $reply['total']]);
                $this->assertSame(['enabled' => true, 'rate' => 8.875, 'amount' => $web['tax']], $reply['tax']);
                $this->assertSame('EUR', $reply['currency']);
                $this->assertSame(['user_id' => $this->manager, 'name' => 'Manager'], $reply['billed_user']);
            }
            $this->assertSame($group, $shown['group_by']);
        }
    }

    /** Catches: an omitted rate, tax, terms or client becoming empty instead of the form's prefill. */
    public function testCreateUsesTheSameDefaultsAsTheForm(): void
    {
        $this->projectDefaults(['rate' => 95.5, 'terms_days' => 14, 'client' => ['name' => 'Globex', 'address' => 'Main 1', 'email' => 'ap@globex.example']]);
        $id = $this->create()['invoice_id'];
        $stored = $this->container['invoiceModel']->load($this->projectId, $id);

        $form = $this->drafts()->prefill($this->projectId);
        foreach (['rate', 'tax_enabled', 'tax_rate', 'terms_days', 'client'] as $field) {
            $this->assertSame($form[$field], $stored[$field], $field);
        }
        $this->assertSame([95.5, true, 8.875, 14, 'Globex'], [$stored['rate'], $stored['tax_enabled'], $stored['tax_rate'], $stored['terms_days'], $stored['client']['name']]);
        $this->assertSame([$this->manager, 'draft', 'task'], [$stored['user_id'], $stored['status'], $stored['granularity']]);
    }

    public function testCreateStoresWhatWasAskedFor(): void
    {
        $reply = $this->create(['group_by' => 'total', 'rate' => 100, 'tax_enabled' => false, 'terms_days' => 0, 'client_name' => 'Initech', 'notes' => 'Thanks']);

        $this->assertSame([100.0, false, 'Initech', 'Thanks', 'draft', null], [$reply['rate'], $reply['tax']['enabled'], $reply['client']['name'], $reply['notes'], $reply['status'], $reply['number']]);
        $this->assertSame($reply['issue_date'], $reply['due_date'], 'due on issue');
        $this->assertSame(['start' => '2026-03-01', 'end' => '2026-03-31'], $reply['range']);
        $this->assertStringContainsString('timeinvoice', strtolower($reply['approve_url']));
        $this->assertStringContainsString($reply['invoice_id'], $reply['approve_url']);
        $this->assertSame($reply['approve_url'], $reply['url']);
        $this->assertStringContainsString($reply['invoice_id'], $reply['pdf_url']);
        $this->assertStringStartsWith('http', $reply['url']);
    }

    /** Catches: recomputing an issued invoice, which would change what the client already received. */
    public function testAnIssuedInvoiceKeepsItsFrozenNumbers(): void
    {
        $id = $this->create()['invoice_id'];
        $this->issue($id);
        $before = $this->show($id);
        $this->timeReport([$this->manager => [100.0]]);

        $after = $this->show($id);
        $this->assertSame(['issued', 'INV-2026-001'], [$after['status'], $after['number']]);
        $this->assertSame([$before['total'], $before['hours'], $before['line_items']], [$after['total'], $after['hours'], $after['line_items']]);
        $this->assertNotSame($after['total'], $this->call('previewInvoice', ['project_id' => $this->projectId] + self::RANGE)['total']);
    }

    /** Catches: private business details, or stored fields, leaking into a reply. */
    public function testBusinessDetailsAreNeverReturned(): void
    {
        $id = $this->create()['invoice_id'];
        $this->issue($id);
        $json = json_encode([$this->show($id), $this->call('listInvoices')]);
        $this->assertStringNotContainsString('Private street', $json);
        $this->assertStringNotContainsString('me@example.org', $json);
    }

    // ── Whose hours ──────────────────────────────────────────────────────────

    /** Catches: billing the person who edits a draft instead of the person who created it. */
    public function testAnotherWritersUpdateKeepsTheOwnerAndTheirHours(): void
    {
        $id = $this->create()['invoice_id'];
        $this->signIn($this->member);
        $reply = $this->update($id, ['rate' => 10]);

        $this->assertSame(['user_id' => $this->manager, 'name' => 'Manager'], $reply['billed_user']);
        $this->assertSame(3.83, $reply['hours']);
        $this->assertSame($this->manager, $this->container['invoiceModel']->load($this->projectId, $id)['user_id']);
    }

    /** Catches: a warning that names the billed person's own hours as unbilled, or leaks hours to a member. */
    public function testOtherPeoplesHoursAreCalledOut(): void
    {
        $reply = $this->create();
        $this->assertSame(['people' => 1, 'hours' => 4.0], $reply['unbilled']);
        $this->assertStringContainsString('4.00', implode(' ', $reply['warnings']));

        $this->signIn($this->member);
        $this->container['projectUserRoleModel']->changeUserRole($this->projectId, $this->member, 'project-manager');
        $this->assertSame(['people' => 1, 'hours' => 4.0], $this->show($reply['invoice_id'])['unbilled'], 'seen by the other manager, the draft still bills its owner');

        $this->container['projectUserRoleModel']->changeUserRole($this->projectId, $this->member, 'project-member');
        $this->assertSame(['people' => null, 'hours' => null], $this->show($reply['invoice_id'])['unbilled'], 'a member may not see others\' hours');

        $this->timeReport([$this->manager => [1.0]]);
        $this->signIn($this->manager);
        $this->assertNull($this->show($reply['invoice_id'])['unbilled']);
    }

    public function testWarningsSayWhatAPersonShouldNotice(): void
    {
        $this->timeReport([]);
        $warnings = $this->create(['rate' => 0])['warnings'];
        $this->assertCount(3, $warnings);
        $this->assertStringContainsString('No hours', $warnings[0]);
        $this->assertStringContainsString('Manager', $warnings[0]);
        $this->assertStringContainsString('rate is 0', $warnings[1]);
        $this->assertStringContainsString('client name', $warnings[2]);

        $this->timeReport([$this->manager => [1.0]]);
        $this->assertSame([], $this->create(['client_name' => 'Globex'])['warnings']);
    }

    public function testAnOwnerWhoLeftTheProjectGetsAClearMessage(): void
    {
        $id = $this->create()['invoice_id'];
        $this->container['projectUserRoleModel']->removeUser($this->projectId, $this->manager);
        $this->signIn($this->member);
        $rows = $this->invoiceRows();

        $this->assertInvalid(fn () => $this->show($id), 'can no longer open the project');
        $this->assertInvalid(fn () => $this->update($id, ['rate' => 1]), 'can no longer open the project');
        $this->assertSame($rows, $this->invoiceRows(), 'a refused update stores nothing');
    }

    /** Catches: removing setCurrentTimezone(), which would bill hours near midnight on another day. */
    public function testHoursAreCutInTheCallersTimezone(): void
    {
        $this->signIn($this->manager, 'America/New_York');
        date_default_timezone_set('UTC');
        $this->call('previewInvoice', ['project_id' => $this->projectId] + self::RANGE);
        date_default_timezone_set('UTC');
        $id = $this->create()['invoice_id'];
        date_default_timezone_set('UTC');
        $this->show($id);
        date_default_timezone_set('UTC');
        $this->update($id, ['rate' => 1]);

        $zones = array_unique(array_column($this->container['timeReportModel']->calls, 6));
        $this->assertSame(['America/New_York'], $zones);
    }

    // ── Who may read and write ───────────────────────────────────────────────

    /** Catches: a missing or weakened access check on any action. */
    public function testEveryMemberReadsAndOnlyWritersWrite(): void
    {
        $id = $this->create()['invoice_id'];
        $this->container['projectUserRoleModel']->addUser($this->projectId, 1, 'project-viewer');
        foreach ([1 => true, $this->manager => true, $this->member => true, $this->viewer => false] as $user => $writes) {
            $this->signIn($user);
            $this->assertSame($id, $this->show($id)['invoice_id']);
            $this->assertNotSame([], $this->call('listInvoices', ['project_id' => $this->projectId])['invoices']);
            $this->assertArrayHasKey('total', $this->call('previewInvoice', ['project_id' => $this->projectId] + self::RANGE));
            $before = $this->invoiceRows();
            if ($writes) {
                $this->assertNotSame($id, $this->create()['invoice_id']);
                $this->assertSame(7.0, $this->update($id, ['rate' => 7])['rate']);
            } else {
                $this->assertDenied(fn () => $this->create());
                $this->assertDenied(fn () => $this->update($id, ['rate' => 1]));
                $this->assertSame($before, $this->invoiceRows());
            }
        }
    }

    public function testOutsidersClosedAndUnknownProjectsAreDenied(): void
    {
        $id = $this->create()['invoice_id'];
        $rows = $this->invoiceRows();
        $denied = function (int $project) use ($id): void {
            $this->assertDenied(fn () => $this->call('listInvoices', ['project_id' => $project]));
            $this->assertDenied(fn () => $this->show($id, ['project_id' => $project]));
            $this->assertDenied(fn () => $this->call('previewInvoice', ['project_id' => $project] + self::RANGE));
            $this->assertDenied(fn () => $this->create(['project_id' => $project]));
            $this->assertDenied(fn () => $this->update($id, ['project_id' => $project, 'rate' => 1]));
        };
        // An administrator outside the project is an outsider here, as on the page.
        foreach ([$this->stranger, 1] as $user) {
            $this->signIn($user);
            $denied($this->projectId);
            $this->assertSame([], $this->call('listInvoices')['invoices']);
        }
        $this->signIn($this->manager);
        $denied(99999);
        $this->container['projectModel']->disable($this->projectId);
        $denied($this->projectId);
        $this->assertSame([[], []], [$this->call('listInvoices')['invoices'], $this->call('listInvoices')['outstanding']]);

        $_SESSION = [];
        $denied($this->projectId);
        $this->assertDenied(fn () => $this->call('listInvoices'));
        $this->assertSame($rows, $this->invoiceRows());
    }

    /** Catches: loading an invoice by id alone. */
    public function testAnInvoiceIsOnlyFoundInItsOwnProject(): void
    {
        $id = $this->create()['invoice_id'];
        $other = $this->project('Other');
        $this->container['projectUserRoleModel']->addUser($other, $this->manager, 'project-manager');

        $this->assertInvalid(fn () => $this->show($id, ['project_id' => $other]), 'No invoice');
        $this->assertInvalid(fn () => $this->update($id, ['project_id' => $other, 'rate' => 1]), 'No invoice');
        $this->assertInvalid(fn () => $this->update('made-up', ['rate' => 1]), 'No invoice');
        $this->assertCount(1, $this->invoiceRows(), 'an unknown id must not become a new draft');
    }

    // ── Update ───────────────────────────────────────────────────────────────

    /** Catches: createDraft() replacing every field that was not sent. */
    public function testUpdateKeepsEverythingThatWasNotSent(): void
    {
        $id = $this->create(['group_by' => 'week', 'client_name' => 'Globex', 'client_email' => 'ap@globex.example', 'notes' => 'Hello', 'terms_days' => 7])['invoice_id'];
        $before = $this->container['invoiceModel']->load($this->projectId, $id);

        $this->update($id, ['end_date' => '2026-03-15', 'client_name' => 'Globex Corp', 'tax_enabled' => false]);

        $after = $this->container['invoiceModel']->load($this->projectId, $id);
        $expected = array_replace($before, ['range' => ['start' => '2026-03-01', 'end' => '2026-03-15'], 'tax_enabled' => false]);
        $expected['client']['name'] = 'Globex Corp';
        $this->assertEquals($expected, $after);
        $this->assertCount(1, $this->invoiceRows());
    }

    public function testIssuedAndPaidInvoicesCannotBeUpdated(): void
    {
        $id = $this->create()['invoice_id'];
        $this->issue($id);
        $rows = $this->invoiceRows();
        $this->assertInvalid(fn () => $this->update($id, ['rate' => 1]), 'Only draft');
        $this->assertSame($rows, $this->invoiceRows());
        $this->container['invoiceModel']->markPaid($this->projectId, $id);
        $this->assertInvalid(fn () => $this->update($id, ['rate' => 1]), 'Only draft');
    }

    // ── List ─────────────────────────────────────────────────────────────────

    /** Catches: listing another project's invoices, mixing currencies, or leaking the stored "sent" status. */
    public function testListCoversOnlyTheCallersProjects(): void
    {
        $draft = $this->create(['client_name' => 'Globex'])['invoice_id'];
        $issued = $this->create(['client_name' => 'Globex'])['invoice_id'];
        $total = $this->issue($issued)['total'];
        $foreign = $this->project('Foreign');
        $theirs = $this->container['invoiceModel']->createDraft($foreign, $this->stranger, ['client' => ['name' => 'Secret']]);
        $this->container['invoiceModel']->send($foreign, $theirs, ['issue_date' => '2026-03-31', 'total' => 5.0, 'currency' => ['code' => 'EUR', 'symbol' => '€']]);

        $list = $this->call('listInvoices');
        $this->assertEqualsCanonicalizing([$draft, $issued], array_column($list['invoices'], 'invoice_id'));
        $this->assertSame([['currency' => 'USD', 'total' => $total, 'invoices' => 1]], $list['outstanding']);
        $this->assertNull($list['next_offset']);

        $row = $this->call('listInvoices', ['status' => 'issued'])['invoices'];
        $this->assertCount(1, $row);
        $this->assertSame([
            'invoice_id' => $issued, 'project_id' => $this->projectId, 'number' => 'INV-2026-001', 'status' => 'issued',
            'range' => ['start' => '2026-03-01', 'end' => '2026-03-31'], 'issue_date' => '2026-04-01', 'due_date' => '2026-05-01',
            'client_name' => 'Globex', 'currency' => 'USD', 'total' => $total,
        ], $row[0]);
        $row = $this->call('listInvoices', ['status' => 'draft'])['invoices'];
        $this->assertSame([$draft, 'draft', null, null], [$row[0]['invoice_id'], $row[0]['status'], $row[0]['number'], $row[0]['total']]);
        $this->assertSame([], $this->call('listInvoices', ['status' => 'paid'])['invoices']);
        $this->assertNotSame([], array_slice($this->container['timeReportModel']->calls, 0, 1));
    }

    /** Catches: computing a draft per listed row, one time report each. */
    public function testListRunsNoTimeReport(): void
    {
        $this->create();
        $calls = count($this->container['timeReportModel']->calls);
        $this->call('listInvoices');
        $this->assertCount($calls, $this->container['timeReportModel']->calls);
    }

    /** Catches: an unbounded list, and pages that overlap when many invoices share a second. */
    public function testInvoicesPage(): void
    {
        $this->container['db']->startTransaction();
        for ($i = 0; $i < 201; $i++) {
            $this->container['invoiceModel']->createDraft($this->projectId, $this->manager, []);
        }
        $this->container['db']->closeTransaction();

        $default = $this->call('listInvoices');
        $this->assertSame([50, 50], [count($default['invoices']), $default['next_offset']]);
        $first = $this->call('listInvoices', ['limit' => 200]);
        $last = $this->call('listInvoices', ['limit' => 200, 'offset' => 200]);
        $this->assertSame([200, 200, 1, null], [count($first['invoices']), $first['next_offset'], count($last['invoices']), $last['next_offset']]);
        $ids = array_column([...$first['invoices'], ...$last['invoices']], 'invoice_id');
        $this->assertCount(201, array_unique($ids));
        $newest = $ids; // ids start with the creation second
        rsort($newest);
        $this->assertSame($newest, $ids);
    }

    /** Catches: totals summed from a page of line items. */
    public function testLineItemsPageWhileTotalsStayWhole(): void
    {
        $this->timeReport([$this->manager => array_fill(0, 201, 1.0)]);
        $created = $this->create(['rate' => 10, 'tax_enabled' => false]);
        $this->assertSame([50, 50, 201, 2010.0], [count($created['line_items']), $created['next_offset'], $created['line_count'], $created['total']]);
        $last = $this->show($created['invoice_id'], ['limit' => 200, 'offset' => 200]);
        $this->assertSame([1, null, 201.0, 2010.0], [count($last['line_items']), $last['next_offset'], $last['hours'], $last['total']]);
        $this->assertSame(['label' => '#200 task', 'hours' => 1.0, 'amount' => 10.0], $last['line_items'][0]);
    }

    // ── Arguments ────────────────────────────────────────────────────────────

    /** Catches: skipping the shared validation in any action that takes billing fields. */
    public function testBadBillingFieldsAreRefusedAndStoreNothing(): void
    {
        $id = $this->create()['invoice_id'];
        $rows = $this->invoiceRows();
        $bad = [
            ['start_date' => '2026-02-31'], ['start_date' => '2026-04-01'], ['end_date' => ''], ['end_date' => 'tomorrow'],
            ['rate' => -1], ['tax_rate' => 101], ['tax_rate' => -1], ['group_by' => 'user'],
        ];
        foreach ($bad as $args) {
            $this->assertInvalid(fn () => $this->call('previewInvoice', $args + ['project_id' => $this->projectId] + self::RANGE), '');
            $this->assertInvalid(fn () => $this->create($args), '');
            $this->assertInvalid(fn () => $this->update($id, $args), '');
        }
        foreach ([['terms_days' => 366], ['terms_days' => -1], ['client_name' => str_repeat('a', 201)], ['client_address' => str_repeat('a', 1001)], ['client_email' => str_repeat('a', 255)], ['notes' => str_repeat('a', 5001)]] as $args) {
            $this->assertInvalid(fn () => $this->create($args), '');
            $this->assertInvalid(fn () => $this->update($id, $args), '');
        }
        foreach ([['limit' => 0], ['limit' => 201], ['offset' => -1], ['status' => 'sent']] as $args) {
            $this->assertInvalid(fn () => $this->call('listInvoices', $args), '');
        }
        $this->assertInvalid(fn () => $this->show($id, ['limit' => 201]), 'limit');
        $this->assertSame($rows, $this->invoiceRows());
    }

    // ── What the tools cannot do ─────────────────────────────────────────────

    /** Catches: any write behind the tool that read-only tokens may call. */
    public function testReadsWriteNothing(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Counts writes with SQLite\'s total_changes().');
        }
        $id = $this->create()['invoice_id'];
        $writes = fn (): int => (int) $this->container['db']->getConnection()->query('SELECT total_changes()')->fetchColumn();
        $before = $writes();
        $this->call('listInvoices');
        $this->show($id);
        $this->call('previewInvoice', ['project_id' => $this->projectId] + self::RANGE);
        $this->assertSame($before, $writes());
    }

    /** Catches: a handler that issues, pays or deletes. Those stay with a person. */
    public function testNothingIssuesPaysOrDeletes(): void
    {
        $source = file_get_contents(dirname(__DIR__) . '/Model/McpInvoices.php');
        $this->assertDoesNotMatchRegularExpression('/->(send|markPaid|delete)\(/', $source);

        $id = $this->create()['invoice_id'];
        $this->update($id, ['rate' => 5]);
        $this->assertSame(['draft'], array_column($this->invoiceRows(), 'status'));
        $this->assertSame('', $this->container['configModel']->get('timeinvoice_counter', ''));
    }
}
