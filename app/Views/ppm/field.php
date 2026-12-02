<?php
$val=$value??'';$type=$field['type'];$disabled=$readonly?'disabled':'';
$nameEsc=esc($name,'attr');$valEsc=esc((string)$val,'attr');
$required=($field['required']??false)?'data-required="true"':'';
?>
<?php if($readonly): ?>
<span class="record-value"><?php
if($type==='boolean'&&$val!=='')echo $val?'Yes':'No';
elseif($type==='lot_reference'&&$val!==''){ $found=null;foreach($lots as $l)if($l['id']===$val){$found=$l;break;} ?><a href="<?= site_url('traceability').'?root='.rawurlencode((string)$val) ?>"><?= esc($found['code']??(string)$val) ?></a><?php }
else echo esc((string)$val);
?></span>
<?php elseif(in_array($type,['boolean','select'],true)): ?>
<select class="form-select form-select-sm" name="<?= $nameEsc ?>" aria-label="<?= esc($field['label'],'attr') ?>" <?= $required ?>><option value="">Select</option>
<?php $options=$type==='boolean'?['1'=>'Yes','0'=>'No']:array_combine($field['options'],$field['options']);foreach($options as $k=>$label): ?><option value="<?= esc((string)$k,'attr') ?>" <?= (string)$val===(string)$k?'selected':'' ?>><?= esc($label) ?></option><?php endforeach ?></select>
<?php elseif(in_array($type,['supplier_reference','equipment_reference','location_reference'],true)): $ref=match($type){'supplier_reference'=>'suppliers','equipment_reference'=>'equipment','location_reference'=>'storage_locations'}; ?>
<select class="form-select form-select-sm" name="<?= $nameEsc ?>" aria-label="<?= esc($field['label'],'attr') ?>" <?= $required ?>><option value="">Select</option><?php foreach($references[$ref] as $r): ?><option value="<?= esc($r['id'],'attr') ?>" <?= (string)$val===(string)$r['id']?'selected':'' ?>><?= esc($r['name']) ?></option><?php endforeach ?></select>
<?php else: ?>
<input class="form-control form-control-sm <?= $type==='lot_reference'?'lot-input':'' ?>" name="<?= $nameEsc ?>" aria-label="<?= esc($field['label'],'attr') ?>" value="<?= $valEsc ?>" type="<?= in_array($type,['date','time'],true)?$type:'text' ?>" <?= in_array($type,['number','decimal'],true)?'inputmode="decimal"':'' ?> <?= $type==='lot_reference'?'list="lot-options" placeholder="Lot ID or select code"':'' ?> <?= $required ?>>
<?php endif ?>
