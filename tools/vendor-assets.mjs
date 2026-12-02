import {mkdir,copyFile} from 'node:fs/promises';
const assets={
'bootstrap.min.css':'bootstrap/dist/css/bootstrap.min.css',
'bootstrap.bundle.min.js':'bootstrap/dist/js/bootstrap.bundle.min.js',
'jquery.min.js':'jquery/dist/jquery.min.js',
'dataTables.min.js':'datatables.net/js/dataTables.min.js',
'dataTables.bootstrap5.min.js':'datatables.net-bs5/js/dataTables.bootstrap5.min.js',
'dataTables.bootstrap5.min.css':'datatables.net-bs5/css/dataTables.bootstrap5.min.css',
'cytoscape.min.js':'cytoscape/dist/cytoscape.min.js',
'chart.umd.js':'chart.js/dist/chart.umd.js',
'tom-select.complete.min.js':'tom-select/dist/js/tom-select.complete.min.js',
'tom-select.bootstrap5.min.css':'tom-select/dist/css/tom-select.bootstrap5.min.css'
};
await mkdir('public/assets/vendor',{recursive:true});
for(const [name,source] of Object.entries(assets)){
    await copyFile('node_modules/'+source,'public/assets/vendor/'+name);
}
console.log('Local frontend assets installed.');
