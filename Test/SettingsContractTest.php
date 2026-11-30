<?php

namespace Kanboard\Plugin\TimeInvoice\Test;

require_once 'tests/units/Base.php';

use Dom\HTMLDocument;
use Kanboard\Core\Plugin\Hook;
use Kanboard\Plugin\TimeInvoice\Plugin;
use KanboardTests\units\Base;

class SettingsContractTest extends Base
{
    public function testSettingsPageFollowsTheSplitContract(): void
    {
        $hook = new Hook();
        $this->container['hook'] = $hook;
        (new Plugin($this->container))->initialize();
        $params = ['values' => [
            'business' => ['name' => 'Example Studio', 'address' => "1 Main Street\nNewburgh", 'email' => 'billing@example.com'],
            'currency' => ['code' => 'USD', 'symbol' => '$'],
            'rate' => 125.5,
            'tax_enabled' => true,
            'tax_rate' => 8.25,
            'terms_days' => 30,
            'terms' => 'Thank you.',
            'number_format' => 'INV-{YYYY}-{seq}',
            'ai_style' => 'Use a concise tone.',
        ]];
        $template = $this->container['template'];
        $document = HTMLDocument::createFromString($template->render('TimeInvoice:invoice/settings', $params), LIBXML_NOERROR);

        $pages = $document->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages, 'Expected one settings-page');
        $page = $pages->item(0);
        $this->assertSame('split', $page->getAttribute('data-layout'));
        $this->assertCount(0, $document->querySelectorAll('[style]'));

        $forms = $document->querySelectorAll('form');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $this->assertTrue($form->hasAttribute('data-settings-form'));
        $this->assertNotNull($form->querySelector('input[name="csrf_token"]'));
        $this->assertCount(1, $document->querySelectorAll('[data-slot="save-bar"]'));
        $bar = $form->querySelector('[data-slot="save-bar"].form-actions');
        $this->assertNotNull($bar);
        $this->assertSame('Save', trim($bar->querySelector('button[type="submit"]')?->textContent ?? ''));
        $this->assertNull($bar->querySelector('[data-action="discard"]'));

        $expectedSections = [
            'Business' => ['business_name' => 'md', 'business_address' => 'full', 'business_email' => 'md'],
            'Money' => ['currency_code' => 'xs', 'currency_symbol' => 'xs', 'rate' => 'sm',
                'tax_enabled' => null, 'tax_rate' => 'xs', 'terms_days' => 'xs'],
            'Invoices' => ['terms' => 'full', 'number_format' => 'md', 'ai_style' => 'full'],
        ];
        $sections = $form->querySelectorAll('section[data-slot="settings-section"]');
        $this->assertCount(3, $sections);
        $this->assertCount(12, $form->querySelectorAll('[data-slot="setting"]'));
        foreach ($sections as $section) {
            $title = trim($section->querySelector('header > h3')?->textContent ?? '');
            $this->assertArrayHasKey($title, $expectedSections);
            $fields = $expectedSections[$title];
            $this->assertCount(count($fields), $section->querySelectorAll('[data-slot="setting"]'));
            foreach ($fields as $name => $width) {
                $control = $section->querySelector('[data-part="control"] [name="' . $name . '"]');
                $this->assertNotNull($control, $name);
                $row = $control->closest('[data-slot="setting"]');
                $this->assertNotNull($row, $name);
                $description = $row->querySelector('[data-part="desc"].form-help');
                $this->assertNotNull($description, $name);
                $this->assertNotSame('', trim($description->textContent), $name);
                $this->assertSame($description->id, $control->getAttribute('aria-describedby'), $name);
                $this->assertNotNull($row->querySelector('label[for="' . $control->id . '"]'), $name);
                $this->assertSame($width, $row->getAttribute('data-width'), $name);
            }
        }
        $this->assertNotNull($form->querySelector('[data-kind="toggle"] input[name="tax_enabled"][data-slot="switch"][role="switch"][checked]'));
        $unit = $form->querySelector('input[name="terms_days"]')?->closest('[data-part="with-unit"]');
        $this->assertSame('days', trim($unit?->textContent ?? ''));

        $modules = [];
        $this->assertSame(['settings'], $hook->merge('kit:modules', $modules, ['TimeInvoiceSettingsController', 'TimeInvoice']));
        $modules = [];
        $this->assertSame([], $hook->merge('kit:modules', $modules, ['ProjectSettingsController', 'TimeInvoice']));

        $hook->on('template:layout:js', ['template' => 'plugins/Harbor/Assets/js/kit-settings.js']);
        $document = HTMLDocument::createFromString($template->render('TimeInvoice:invoice/settings', $params), LIBXML_NOERROR);
        $this->assertNotNull($document->querySelector('[data-slot="save-bar"] button[data-action="discard"]'));
    }
}
