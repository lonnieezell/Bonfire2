<?php

namespace Tests\Support\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * An app's own name column, for the tests of Users::$nameFields.
 */
class AddDisplayNameToUsers extends Migration
{
    public function up()
    {
        $this->forge->addColumn('users', [
            'display_name' => [
                'type'       => 'varchar',
                'constraint' => 255,
                'null'       => true,
            ],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('users', 'display_name');
    }
}
