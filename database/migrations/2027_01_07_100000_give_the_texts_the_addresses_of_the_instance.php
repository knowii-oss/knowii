<?php

use App\Contracts\Files\ChangesFileAddresses;
use Illuminate\Database\Migrations\Migration;

/**
 * The stored texts and their HTML get the address of the instance for their images: `/files/...` in place of `/storage/...`
 * (#1945, ADR 0098). It is the command `files:addresses`: in parts, so it is not one transaction, and a run that stopped goes on
 * at the next one. The way back gives the same bytes as before, and stops when an image is on another disk than the public one.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        app(ChangesFileAddresses::class)->change();
    }

    public function down(): void
    {
        app(ChangesFileAddresses::class)->change(back: true);
    }
};
