<?php
$masterAction = 'administration/master/' . $masterType . ($editingMaster ? '/' . $editingMaster['id'] : '');
?>
<?= view('ppm/components/dialog_header', [
    'heading' => 'master-editor-title',
    'title' => $editingMaster ? 'Edit ' . $editingMaster['name'] : 'Add master record',
]) ?>
<div class="ppm-dialog-body">
    <form method="post" action="<?= site_url($masterAction) ?>">
      <?= csrf_field() ?><?php if($editingMaster): ?><input type="hidden" name="version" value="<?= esc($editingMaster['version'],'attr') ?>"><?php endif ?>
      <div class="row g-3"><div class="col-md-4"><label for="master-code" class="form-label">Code</label><input id="master-code" class="form-control" name="code" required maxlength="50" value="<?= esc($editingMaster['code']??'','attr') ?>" <?= $editingMaster?'readonly':'' ?>></div><div class="col-md-8"><label for="master-name" class="form-label">Name</label><input id="master-name" class="form-control" name="name" required maxlength="<?= $masterType==='departments'?150:180 ?>" value="<?= esc($editingMaster['name']??'','attr') ?>"></div>
      <?php if($masterType==='materials'): ?><div class="col-md-4"><label for="material-unit" class="form-label">Stock unit</label><input id="material-unit" class="form-control" name="unit" required maxlength="24" placeholder="kg" value="<?= esc($editingMaster['unit']??'','attr') ?>" <?= $editingMaster?'readonly':'' ?>></div><?php endif ?>
      <?php if($editingMaster): ?><div class="col-12"><input type="hidden" name="active" value="0"><label class="form-check"><input type="checkbox" class="form-check-input" name="active" value="1" <?= $editingMaster['active']?'checked':'' ?>><span class="form-check-label">Active for new records</span></label></div><div class="col-12"><label for="master-reason" class="form-label">Reason for change</label><input id="master-reason" class="form-control" name="reason" required maxlength="500"></div><?php endif ?>
      </div><div class="ppm-dialog-actions"><button class="btn btn-outline-secondary" type="button" data-editor-close>Cancel</button><button class="btn btn-primary"><?= $editingMaster?'Save master data':'Add master data' ?></button></div>
    </form>
</div>
