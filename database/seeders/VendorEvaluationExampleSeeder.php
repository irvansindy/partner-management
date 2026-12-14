<?php

namespace Database\Seeders;

use App\Models\{User, VendorRubric};
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class VendorEvaluationExampleSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $name = 'SIMULASI - Evaluasi Vendor Berbobot Desember 2026';
            $existing = VendorRubric::where('name',$name)->first();
            if ($existing && DB::table('vendor_evaluation_forms')->where('rubric_id',$existing->id)->where('is_simulation',true)->exists()) {
                $this->command->info('Contoh sudah tersedia; tidak membuat duplikat.');
                return;
            }
            $source = DB::table('vendor_evaluation_forms')->where('is_simulation',false)->orderBy('id')->first();
            if (!$source) throw new \RuntimeException('Tidak ada evaluasi sumber untuk memilih vendor dan alur.');
            $sourceTemplate = VendorRubric::findOrFail($source->rubric_id);
            $flow = DB::table('vendor_evaluation_flows')->find($sourceTemplate->approval_flow_id);
            if (!$flow) throw new \RuntimeException('Alur approval tidak tersedia.');
            $configured = json_decode($flow->reviewers,true);
            $stages = array_is_list($configured) ? $configured : collect($configured)->map(fn($users,$stage)=>['criteria_stage'=>$stage,'users'=>$users])->values()->all();
            $creator = User::role('super-user')->get()->first(fn($user)=>$user->isPurchasing());
            if (!$creator || !$stages || collect($stages)->contains(fn($stage)=>empty($stage['users']))) throw new \RuntimeException('Creator Purchasing atau PIC alur belum lengkap.');
            $criteria = [];
            foreach ($stages as $index=>$stage) {
                $key = 'step_'.($index+1);
                $criteria[] = ['stage'=>$key,'title'=>'Ketepatan pengiriman','type'=>'ratio','unit'=>'%','weight'=>3,'direction'=>'higher','score_target'=>100,'details'=>'Persentase pengiriman tepat waktu = jumlah tepat waktu / seluruh pengiriman × 100. Lampirkan rekap tanggal PO dan penerimaan. Contoh ini memakai data hipotetis.'];
                $criteria[] = ['stage'=>$key,'title'=>'Waktu tanggapan keluhan','type'=>'target','unit'=>'jam','target'=>24,'weight'=>2,'direction'=>'lower','score_target'=>24,'details'=>'Rata-rata jam dari keluhan tercatat sampai tanggapan pertama vendor. Target maksimal 24 jam; nilai lebih rendah lebih baik. Gunakan catatan korespondensi.'];
                $criteria[] = ['stage'=>$key,'title'=>'Kelengkapan bukti penyelesaian','type'=>'rating','weight'=>1,'details'=>"Tidak ada bukti penyelesaian.\nBukti tersedia untuk kurang dari 50% kasus.\nBukti tersedia untuk 50–79% kasus.\nBukti tersedia untuk 80–99% kasus.\nBukti lengkap untuk seluruh kasus."];
                $criteria[] = ['stage'=>$key,'title'=>'Catatan dan tindak lanjut','type'=>'narrative','details'=>'Jelaskan bukti, kelemahan, dan tindak lanjut. Nyatakan bila data hanya simulasi.'];
            }
            $rubric = VendorRubric::create(['name'=>$name,'family'=>Str::uuid()->toString(),'version'=>1,'status'=>'published','area'=>$sourceTemplate->area,'office_id'=>$sourceTemplate->office_id,'department_id'=>$sourceTemplate->department_id,'department_name'=>$sourceTemplate->department_name,'kind'=>$sourceTemplate->kind,'approval_flow_id'=>$flow->id,'approval_stages'=>$stages,'criteria'=>$criteria,'scoring_policy'=>['excellent'=>90,'good'=>75,'fair'=>60]]);
            $id = DB::table('vendor_evaluation_forms')->insertGetId(['vendor_id'=>$source->vendor_id,'created_by'=>$creator->id,'rubric_id'=>$rubric->id,'period_start'=>'2026-12-01','period_end'=>'2026-12-31','stage'=>'approved','is_simulation'=>true,'created_at'=>now(),'updated_at'=>now()]);
            foreach ($stages as $index=>$stage) {
                foreach (array_values($stage['users']) as $position=>$pic) {
                    $offset = $index*4;
                    $first = $position % 2 === 0;
                    $answers = [$offset=>$first ? 96 : 88,$offset+1=>$first ? 24 : 48,$offset+2=>$first ? 5 : 4,$offset+3=>'SIMULASI OTOMATIS, bukan pernyataan PIC. '.($first ? 'Contoh: 96 dari 100 pengiriman tepat waktu; respons 24 jam; seluruh kasus memiliki bukti.' : 'Contoh: 88 dari 100 pengiriman tepat waktu; respons 48 jam; 90% kasus memiliki bukti. Perbaiki kecepatan respons dan kelengkapan dokumen.')];
                    DB::table('vendor_evaluation_reviews')->insert(['form_id'=>$id,'user_id'=>$pic,'stage'=>'step_'.($index+1),'criteria_stage'=>'step_'.($index+1),'decision'=>'approved','answers'=>json_encode($answers),'decided_at'=>now()]);
                }
            }
            $this->command->info('Template #'.$rubric->id.'; simulasi evaluasi #'.$id.' dibuat lengkap.');
        });
    }
}
