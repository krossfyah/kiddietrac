<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/* ALBERTA ECE LEVELS (2026-12-04). The CA-AB profile offers Level 1 / 2 / 3 Early Childhood Educator certifications
   (AB_ECE_L1..L3) and validation accepted them, but staff_certifications.cert_type is an ENUM without them: saving one
   failed in the database. Values are only appended, never removed or reordered (existing rows keep their index), as in
   2026_10_09_340000_cert_types and 2026_10_28_240000_california_checks_and_certs. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE staff_certifications MODIFY cert_type ENUM("
            . "'RECE','ECE_Assistant','First_Aid','CPR','Food_Handler','VSC','WHMIS','custom',"
            . "'Vulnerable_Sector_Check','Health_Card','Other','Child_Abuse_Training','Communicable_Disease','Orientation','OPIN',"
            . "'TB_Clearance','Staff_Immunizations','Mandated_Reporter','Health_Safety_15','ECE_Units','CD_Permit',"
            . "'AB_ECE_L1','AB_ECE_L2','AB_ECE_L3'"
            . ") NOT NULL");
    }

    public function down(): void
    {
    }
};
