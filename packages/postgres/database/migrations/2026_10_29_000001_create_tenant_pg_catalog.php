<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Packman\Schema\Laravel\PackmanMigration;

return new class extends PackmanMigration
{
    public function up(): void
    {
        Schema::create('tenant_pg_clusters', function (Blueprint $table): void {
            $this->uuidPrimary($table);
            $table->string('status');
            $table->unsignedInteger('template_version');
            $table->unsignedInteger('database_count')->default(0);
            $table->unsignedInteger('capacity')->default(0);
        });

        Schema::create('tenant_pg_templates', function (Blueprint $table): void {
            $this->uuidPrimary($table);
            $table->unsignedInteger('version')->unique();
            $table->string('status');
            $table->string('db_name', 63)->unique();
            $table->string('schema_hash', 64)->nullable();
        });

        Schema::create('tenant_pg_resources', function (Blueprint $table): void {
            $this->uuidPrimary($table);
            $table->uuid('cluster_id');
            $table->unsignedInteger('template_version');
            $table->string('status');
            $table->timestamp('deleted_at')->nullable();
            $table->string('signup_key', 128)->nullable();
            $table->string('signup_request_digest', 64)->nullable();
            $table->uuid('signup_cluster_id')->nullable();
            $table->uuid('signup_template_id')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->string('resource_ref', 128)->nullable()->unique();
            $table->string('incarnation', 128)->nullable();
            $table->string('database_name', 63)->nullable()->unique();
            $table->string('route_revision', 128)->nullable();
            $table->string('recovery_generation', 128)->nullable();
            $table->boolean('capacity_released')->default(false);
            $table->unique('signup_key', 'tenant_pg_resources_signup_key_uq');
        });

        // Mirrors Internal\Database\ResourceStatus; product states never live in this column.
        DB::statement("ALTER TABLE tenant_pg_resources
            ADD CONSTRAINT tenant_pg_resources_status_check CHECK (status IN ('provisioning', 'pending', 'ready', 'exporting', 'exported', 'deleting', 'deleted', 'quarantined', 'recovering'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_pg_resources');
        Schema::dropIfExists('tenant_pg_templates');
        Schema::dropIfExists('tenant_pg_clusters');
    }
};
