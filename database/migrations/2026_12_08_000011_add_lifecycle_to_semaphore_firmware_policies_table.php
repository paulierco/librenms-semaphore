<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('semaphore_firmware_policies')) {
            return;
        }

        Schema::table('semaphore_firmware_policies', static function (Blueprint $table): void {
            if (! Schema::hasColumn('semaphore_firmware_policies', 'end_of_sale_date')) {
                $table->string('end_of_sale_date', 10)->nullable();
            }
            if (! Schema::hasColumn('semaphore_firmware_policies', 'end_of_support_date')) {
                $table->string('end_of_support_date', 10)->nullable();
            }
            if (! Schema::hasColumn('semaphore_firmware_policies', 'end_of_security_date')) {
                $table->string('end_of_security_date', 10)->nullable();
            }
            if (! Schema::hasColumn('semaphore_firmware_policies', 'approved_branches')) {
                $table->string('approved_branches', 160)->default('');
            }
            if (! Schema::hasColumn('semaphore_firmware_policies', 'prohibited_versions')) {
                $table->string('prohibited_versions', 255)->default('');
            }
            if (! Schema::hasColumn('semaphore_firmware_policies', 'cve_severity')) {
                $table->string('cve_severity', 16)->default('none');
            }
            if (! Schema::hasColumn('semaphore_firmware_policies', 'required_intermediate_version')) {
                $table->string('required_intermediate_version', 80)->default('');
            }
            if (! Schema::hasColumn('semaphore_firmware_policies', 'min_bootloader_version')) {
                $table->string('min_bootloader_version', 80)->default('');
            }
            if (! Schema::hasColumn('semaphore_firmware_policies', 'local_image_location')) {
                $table->string('local_image_location', 255)->default('');
            }
            if (! Schema::hasColumn('semaphore_firmware_policies', 'checksum_verified')) {
                $table->boolean('checksum_verified')->default(false);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('semaphore_firmware_policies')) {
            return;
        }

        Schema::table('semaphore_firmware_policies', static function (Blueprint $table): void {
            $cols = [
                'end_of_sale_date', 'end_of_support_date', 'end_of_security_date',
                'approved_branches', 'prohibited_versions', 'cve_severity',
                'required_intermediate_version', 'min_bootloader_version',
                'local_image_location', 'checksum_verified',
            ];
            foreach ($cols as $col) {
                if (Schema::hasColumn('semaphore_firmware_policies', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
