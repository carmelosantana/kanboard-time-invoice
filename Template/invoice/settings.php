<?php
$hasSettingsKit = in_array(
    ['template' => 'plugins/Harbor/Assets/js/kit-settings.js'],
    $this->hook->hook->getListeners('template:layout:js'),
    true
);
?>

<div class="page-header"><h2><?= t('Invoice settings') ?></h2></div>

<div data-slot="settings-page" data-layout="split">
    <form method="post" action="<?= $this->url->href('TimeInvoiceSettingsController', 'save', ['plugin' => 'TimeInvoice']) ?>" autocomplete="off" data-settings-form>
        <?= $this->form->csrf() ?>

        <section id="timeinvoice-business" data-slot="settings-section">
            <header><h3><?= t('Business') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Business name'), 'business_name') ?>
                    <p class="form-help" data-part="desc" id="business-name-desc"><?= t('Enter the name to show under From on the invoice and at the top of the PDF. Leave blank to omit it.') ?></p>
                    <div data-part="control">
                        <?= $this->form->text('business_name', ['business_name' => $values['business']['name'] ?? ''], [], ['aria-describedby="business-name-desc"']) ?>
                    </div>
                </div>
                <div data-slot="setting" data-width="full">
                    <?= $this->form->label(t('Business address'), 'business_address') ?>
                    <p class="form-help" data-part="desc" id="business-address-desc"><?= t('Enter the mailing address to show under From on the invoice page. Use one line per address line, or leave blank to omit it.') ?></p>
                    <div data-part="control">
                        <?= $this->form->textarea('business_address', ['business_address' => $values['business']['address'] ?? ''], [], ['aria-describedby="business-address-desc"']) ?>
                    </div>
                </div>
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Business email'), 'business_email') ?>
                    <p class="form-help" data-part="desc" id="business-email-desc"><?= t('Enter one billing contact email to show under From on the invoice page. Leave blank to omit it.') ?></p>
                    <div data-part="control">
                        <?= $this->form->text('business_email', ['business_email' => $values['business']['email'] ?? ''], [], ['aria-describedby="business-email-desc"']) ?>
                    </div>
                </div>
            </div>
        </section>

        <section id="timeinvoice-money" data-slot="settings-section">
            <header><h3><?= t('Money') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="xs">
                    <?= $this->form->label(t('Currency code'), 'currency_code') ?>
                    <p class="form-help" data-part="desc" id="currency-code-desc"><?= t('Use a three-letter code such as USD or EUR to identify the currency stored with the invoice.') ?></p>
                    <div data-part="control">
                        <?= $this->form->text('currency_code', ['currency_code' => $values['currency']['code'] ?? 'USD'], [], ['aria-describedby="currency-code-desc"']) ?>
                    </div>
                </div>
                <div data-slot="setting" data-width="xs">
                    <?= $this->form->label(t('Currency symbol'), 'currency_symbol') ?>
                    <p class="form-help" data-part="desc" id="currency-symbol-desc"><?= t('Enter a symbol or short prefix such as $, € or USD to print before rates and amounts.') ?></p>
                    <div data-part="control">
                        <?= $this->form->text('currency_symbol', ['currency_symbol' => $values['currency']['symbol'] ?? '$'], [], ['aria-describedby="currency-symbol-desc"']) ?>
                    </div>
                </div>
                <div data-slot="setting" data-width="sm">
                    <?= $this->form->label(t('Default hourly rate'), 'rate') ?>
                    <p class="form-help" data-part="desc" id="hourly-rate-desc"><?= t('Sets the rate shown on new invoice line items by default. Enter 0 or more, in increments of 0.01.') ?></p>
                    <div data-part="control">
                        <?= $this->form->number('rate', $values, [], ['step="0.01"', 'min="0"', 'aria-describedby="hourly-rate-desc"']) ?>
                        <p data-part="error" hidden></p>
                    </div>
                </div>
                <div data-slot="setting" data-kind="toggle">
                    <?= $this->form->label(t('Apply tax by default'), 'tax_enabled') ?>
                    <p class="form-help" data-part="desc" id="tax-enabled-desc"><?= t('Turn on to include a tax line in the totals for new invoices by default. Turn off to omit it by default.') ?></p>
                    <div data-part="control">
                        <?php
                        $taxAttributes = ['data-slot="switch"', 'role="switch"', 'aria-describedby="tax-enabled-desc"'];
                        if (! empty($values['tax_enabled'])) {
                            $taxAttributes[] = 'checked';
                        }
                        ?>
                        <?= $this->form->input('checkbox', 'tax_enabled', ['tax_enabled' => '1'], [], $taxAttributes) ?>
                    </div>
                </div>
                <div data-slot="setting" data-width="xs">
                    <?= $this->form->label(t('Default tax rate'), 'tax_rate') ?>
                    <p class="form-help" data-part="desc" id="tax-rate-desc"><?= t('Sets the percentage shown on the tax line when tax is applied. Enter 0 or more, in increments of 0.01.') ?></p>
                    <div data-part="control">
                        <span data-part="with-unit">
                            <?= $this->form->number('tax_rate', $values, [], ['step="0.01"', 'min="0"', 'aria-describedby="tax-rate-desc"']) ?>
                            %
                        </span>
                        <p data-part="error" hidden></p>
                    </div>
                </div>
                <div data-slot="setting" data-width="xs">
                    <?= $this->form->label(t('Payment terms'), 'terms_days') ?>
                    <p class="form-help" data-part="desc" id="terms-days-desc"><?= t('Adds this many days to the issue date to set the due date printed on new invoices. Enter a whole number of 0 or more. Use 0 for payment due on the issue date.') ?></p>
                    <div data-part="control">
                        <span data-part="with-unit">
                            <?= $this->form->number('terms_days', $values, [], ['min="0"', 'aria-describedby="terms-days-desc"']) ?>
                            <?= t('days') ?>
                        </span>
                        <p data-part="error" hidden></p>
                    </div>
                </div>
            </div>
        </section>

        <section id="timeinvoice-invoices" data-slot="settings-section">
            <header><h3><?= t('Invoices') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="full">
                    <?= $this->form->label(t('Default notes / terms'), 'terms') ?>
                    <p class="form-help" data-part="desc" id="invoice-terms-desc"><?= t('Enter the notes or payment instructions to print below the invoice totals by default. Leave blank for no default notes.') ?></p>
                    <div data-part="control">
                        <?= $this->form->textarea('terms', $values, [], ['aria-describedby="invoice-terms-desc"']) ?>
                    </div>
                </div>
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Invoice number format'), 'number_format') ?>
                    <p class="form-help" data-part="desc" id="number-format-desc"><?= t('Sets the number printed on issued invoices. Use {YYYY} for the year and {seq} for the zero-padded sequence within that year. Leave blank to use INV-{YYYY}-{seq}.') ?></p>
                    <div data-part="control">
                        <?= $this->form->text('number_format', $values, [], ['aria-describedby="number-format-desc"']) ?>
                    </div>
                </div>
                <div data-slot="setting" data-width="full">
                    <?= $this->form->label(t('AI cover-note style instructions'), 'ai_style') ?>
                    <p class="form-help" data-part="desc" id="ai-style-desc"><?= t('Guides the tone and wording of generated cover notes. Leave blank to use the default style. TimeInvoice ignores these instructions when AI Connector is absent.') ?></p>
                    <div data-part="control">
                        <?= $this->form->textarea('ai_style', $values, [], ['aria-describedby="ai-style-desc"']) ?>
                    </div>
                </div>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <?php if ($hasSettingsKit): ?>
                <span data-part="state" role="status"><?= t('All changes saved') ?></span>
                <button type="button" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <?php endif ?>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>
</div>
