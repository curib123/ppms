<?php
namespace App\Database\Seeds;
use CodeIgniter\Database\Seeder;
use App\Modules\Core\Values;
use App\Modules\Forms\Schema;

/**
 * Draft-only catalog reproduced from the supplied Word forms. Each form's sheet
 * layout keeps the printed grid; signature blocks, named personnel and
 * unverified stock mappings are excluded.
 */
final class PpmCatalogSeeder extends Seeder
{
    public function run()
    {
        $departments=['egg'=>'Egg preparation','peanut'=>'Peanut preparation','mixing'=>'Mixing','forming'=>'Forming','baking'=>'Baking','packing'=>'Packaging','materials'=>'Materials','hopia'=>'Hopia','quality'=>'Quality assurance'];
        $ids=[];
        foreach($departments as $code=>$name){
            $r=$this->db->table('departments')->where('code',$code)->get()->getRowArray();
            if(!$r){$this->db->table('departments')->insert(compact('code','name'));$ids[$code]=(int)$this->db->insertID();}else $ids[$code]=(int)$r['id'];
        }
        $materials=[
            ['whole_eggs','Whole eggs','pcs'],['eggwhite','Egg whites','kg'],['eggyolk','Egg yolk','kg'],['frozen_yolk','Frozen egg yolk','kg'],
            ['raw_peanut','Raw peanuts','kg'],['sorted_peanut','Raw sorted peanuts','kg'],['blanched_peanut','Blanched peanuts','kg'],['final_sorted_peanut','Pre-roasted sorted peanuts','kg'],['roasted_peanut','Final roasted peanuts','kg'],['ground_peanut','Ground peanuts','kg'],
            ['sugar','Sugar','kg'],['vanilla','Vanilla','ml'],['pan_greaser','Pan greaser','kg'],['meringue','Meringue','kg'],['mixture','Mixture','kg'],['formed_pk','Formed Peanut Kisses','kg'],['baked_pk','Baked Peanut Kisses','kg'],['pk_20g','Primary-packed Peanut Kisses 20g','pack'],['pk_100g','Primary-packed Peanut Kisses 100g','pack'],['packaging_foil','Packaging foil','pcs'],['packaging_pvc','Packaging PVC','pcs'],['pulverized_pk','Pulverized Peanut Kisses','kg'],['hopia_mixture','Hopia mixture','kg']
        ];
        // Units are proposed base units; confirm before use.
        foreach($materials as [$code,$name,$unit])if(!$this->db->table('materials')->where('code',$code)->countAllResults())$this->db->table('materials')->insert(compact('code','name','unit'));
        $catalog=Values::decode(file_get_contents(__DIR__.'/source-forms.json'));
        foreach($catalog as $key=>$item){
            $schema=Schema::definition($item['schema']);
            $template=$this->db->table('form_templates')->where('template_key',$key)->get()->getRowArray();
            if(!$template){
                $this->db->table('form_templates')->insert(['template_key'=>$key,'document_number'=>$item['document_number'],'title'=>$item['title'],'department_id'=>$ids[$item['department']]]);
                $id=(int)$this->db->insertID();
            }else $id=(int)$template['id'];
            $versions=$this->db->table('form_versions')->where('template_id',$id)->orderBy('revision','DESC')->get()->getResultArray();
            $exists=false;
            foreach($versions as $version){
                if(Values::fingerprint(Values::decode($version['schema_json']))===Values::fingerprint($schema)){$exists=true;break;}
            }
            if($exists)continue;
            $revision=1+(int)($versions[0]['revision']??0);
            // Import a new draft: existing published revisions and their records remain unchanged.
            // A reserved document number is not in use, so its form arrives archived.
            $this->db->table('form_versions')->insert(['template_id'=>$id,'revision'=>$revision,'schema_json'=>Values::json($schema),'document_revision'=>$item['document_revision'],'effective_on'=>$item['effective_on'],'series_number'=>$item['series_number'],'status'=>empty($item['reserved'])?'draft':'archived','review_enabled'=>0,'created_by'=>0]);
        }
        echo "Seeded 24 production form drafts, each drawn as its source sheet; reserved PPM-005 and PPM-006 are archived. Configure authorized material mappings and specifications before publishing.\n";
    }
}
