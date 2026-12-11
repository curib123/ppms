<div class="page-heading">
    <div><h1>Document reviews</h1><p>Follow up on submitted records and see who is assigned to the next review step.</p></div>
    <?php if ($user->can(\Config\AuthGroups::MANAGE_REVIEW_WORKFLOWS)): ?>
        <a class="btn btn-primary" href="<?= site_url('reviews/workflow') ?>">Workflow builder</a>
    <?php endif ?>
</div>
<section class="panel">
<div class="mb-3">
    <label class="form-label" for="review-filter">Show reviews</label>
    <select class="form-select w-auto" id="review-filter">
        <option value="pending">Awaiting review</option>
        <option value="mine">Assigned to me</option>
        <option value="all">All review-enabled records</option>
    </select>
</div>
<div class="table-responsive"><table class="table align-middle" id="reviews-grid"><thead><tr><th>Document</th><th>Production form</th><th>Production date</th><th>Status</th><th>Next reviewer</th><th>Action</th></tr></thead><tbody></tbody></table></div>
</section>
