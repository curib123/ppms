<?php
$val=$value??'';$type=$field['type'];$isCalculated=isset($field['formula']);
$nameEsc=esc($name,'attr');$valEsc=esc(is_bool($val)?($val?'1':'0'):(string)$val,'attr');
$attrs='data-field="'.esc($field['key'],'attr').'" aria-label="'.esc($field['label'],'attr').'"';
if($field['required']??false)$attrs.=' data-required="true"';
if(!empty($lookupMapping))$attrs.=' data-usable="1" data-material-id="'.(int)$lookupMapping['material_id'].'"';
if($isCalculated)$attrs.=' readonly aria-readonly="true" data-calculated="true"';
$referenceType=match($type){'lot_reference'=>'lots','supplier_reference'=>'suppliers','equipment_reference'=>'equipment','location_reference'=>'storage_locations','personnel_reference'=>'personnel','material_reference'=>'materials',default=>null};
$referenceLabel=(string)$val;
if($referenceType&&$val!==''){
    foreach($referenceType==='lots'?$lots:($references[$referenceType]??[]) as $ref){
        if((string)$ref['id']===(string)$val){$referenceLabel=$referenceType==='lots'?$ref['code'].' · '.$ref['material'].' · '.$ref['quantity'].' '.$ref['unit']:($ref['name']??$ref['username']??(string)$val);break;}
    }
}
?>
<?php if($readonly): ?>
<span class="record-value"><?php
if($type==='boolean'&&$val!=='')echo $val?'Yes':'No';
elseif($type==='lot_reference'&&$val!==''&&$canTrace){ ?><a href="<?= site_url('traceability').'?root='.rawurlencode((string)$val) ?>"><?= esc($referenceLabel) ?></a><?php }
else echo esc($referenceType?$referenceLabel:(string)$val);
?></span>
<?php elseif($referenceType): ?>
<select class="form-select form-select-sm" name="<?= $nameEsc ?>" data-lookup="<?= esc($referenceType,'attr') ?>" <?= $attrs ?>><option value="">Search <?= esc(strtolower($field['label'])) ?>…</option><?php if($val!==''): ?><option selected value="<?= $valEsc ?>"><?= esc($referenceLabel) ?></option><?php endif ?></select>
<?php elseif(in_array($type,['boolean','select'],true)): ?>
<select class="form-select form-select-sm" name="<?= $nameEsc ?>" <?= $attrs ?>><option value="">Select</option>
<?php $options=$type==='boolean'?['1'=>'Yes','0'=>'No']:array_combine($field['options'],$field['options']);foreach($options as $k=>$label): ?><option value="<?= esc((string)$k,'attr') ?>" <?= (is_bool($val)?($val?'1':'0'):(string)$val)===(string)$k?'selected':'' ?>><?= esc($label) ?></option><?php endforeach ?></select>
<?php elseif (!empty($multiline) && $type === 'text'): ?>
<textarea class="form-control form-control-sm" name="<?= $nameEsc ?>" <?= $attrs ?>><?= esc((string) $val) ?></textarea>
<?php else: ?>
<input class="form-control form-control-sm" name="<?= $nameEsc ?>" value="<?= $valEsc ?>" type="<?= $type==='datetime'?'datetime-local':(in_array($type,['date','time'],true)?$type:'text') ?>" <?= in_array($type,['number','decimal'],true)?'inputmode="decimal"':'' ?> <?= $type==='datetime'?'step="1"':'' ?> <?= $attrs ?> <?= $isCalculated?'placeholder="Auto" title="Calculated when saved"':'' ?>>
<?php endif ?>
