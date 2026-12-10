<dialog class="ppm-dialog" id="form-setup-guide" aria-labelledby="form-setup-guide-title">
    <?= view('ppm/components/dialog_header', ['heading' => 'form-setup-guide-title', 'title' => 'How to create a form']) ?>
    <div class="ppm-dialog-body">
    <ol class="mt-3 mb-3 ps-3">
        <li class="mb-2">
            <strong>Set up the form.</strong>
            Select <strong>New form</strong>. In <strong>Form details</strong>, enter a title and document number,
            then choose the department that will use it.
        </li>
        <li class="mb-2">
            <strong>Choose what people enter.</strong>
            In <strong>Design worksheet</strong>, add a header field for information entered once, such as Shift,
            or a table column for information entered on each row, such as Weight (kg).
            To reuse Excel headings, copy one row or column of headings, open <strong>Paste headings from Excel</strong>,
            paste into <strong>Headings</strong>, and select <strong>Add headings</strong>.
            Choose the data types and mark required fields.
        </li>
        <li class="mb-2">
            <strong>Review and publish.</strong>
            Choose <strong>Save draft template</strong> to continue designing later.
            When the fields are ready, select <strong>Review &amp; publish</strong>, check the form, and choose <strong>Publish revision</strong>.
        </li>
        <li>
            <strong>Enter production data.</strong>
            In <a href="<?= esc(site_url('production'), 'attr') ?>">Production</a>, choose <strong>New record</strong>,
            select the published form and set the production date.
            To paste from Excel, copy the data cells and paste into the first matching worksheet cell.
            PPMS adds rows as needed within the table's limit. Choose lots and other lookup values using the form controls.
            Check the entries and choose <strong>Save draft</strong> to keep them.
            Choose <strong>Submit saved record</strong> when the data is ready to become official.
        </li>
    </ol>
    <p class="small text-secondary mb-0">
        Use <strong>Calculations</strong> to total or count entries. Set up <strong>Material tracking</strong> when submitting
        the form should record material used or stock produced.
    </p>
        <div class="ppm-dialog-actions"><button class="btn btn-primary" type="button" data-dialog-close>Got it</button></div>
    </div>
</dialog>
