<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable(
    'two_factor_security_keys',
    function (Blueprint $table) {
        $table->increments('id');
        $table->unsignedInteger('user_id');
        // Keys belong to the 2FA enrolment they were added under, so turning 2FA
        // off removes them even when that races with adding one.
        $table->unsignedInteger('two_factor_id');
        $table->string('name', 50);
        // A credential ID can be up to 1023 bytes, too long to index on every
        // database, so uniqueness is enforced on its hash.
        $table->text('credential_id');
        $table->char('credential_hash', 64)->unique();
        $table->text('public_key');
        // An unsigned 32-bit counter, which PostgreSQL's integer can't hold.
        $table->unsignedBigInteger('sign_count')->default(0);
        $table->dateTime('created_at');
        $table->dateTime('last_used_at')->nullable();

        $table->index('user_id');
        $table->index('two_factor_id');
        $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        $table->foreign('two_factor_id')->references('id')->on('two_factor')->onDelete('cascade');
    }
);
