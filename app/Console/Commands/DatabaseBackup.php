<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class DatabaseBackup extends Command
{
    protected $signature = 'backup:database';
    protected $description = 'Backup the database without using mysqldump (handles FK issues)';

    public function handle()
    {
        $database = DB::getDatabaseName();
        $tables = DB::select('SHOW TABLES');

        // Gzipped (SQL compresses ~5-10x); housekeeping:files keeps 14 nightly + 6 monthly copies.
        // Restore: gunzip < FILE.sql.gz | mysql DBNAME
        $filePath = base_path('database/backups/' . date('Y-m-d_H-i-s') . '.sql.gz');
        File::ensureDirectoryExists(dirname($filePath));
        $handle = gzopen($filePath, 'wb6');

        gzwrite($handle, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($tables as $table) {
            $tableName = array_values((array)$table)[0];

            // Drop table if exists
            gzwrite($handle, "DROP TABLE IF EXISTS `$tableName`;\n");

            // Create statement
            $create = DB::select("SHOW CREATE TABLE `$tableName`")[0]->{'Create Table'};
            gzwrite($handle, $create . ";\n\n");

            // Data inserts (streamed row by row, not the whole table in memory)
            $rows = DB::table($tableName)->cursor();
            foreach ($rows as $row) {
                $vals = array_map(function ($v) {
                    return is_null($v) ? 'NULL' : "'" . addslashes($v) . "'";
                }, (array) $row);

                gzwrite($handle, "INSERT INTO `$tableName` VALUES(" . implode(',', $vals) . ");\n");
            }
            gzwrite($handle, "\n\n");
        }

        gzwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");

        gzclose($handle);

        $this->info("Database backup saved to: $filePath");
    }
}
