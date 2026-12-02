<?php
namespace App\Commands;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
final class Maintenance extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:maintenance';
    protected $description='Clean up expired trace traversal sessions.';
    public function run(array $params)
    {
        $db=db_connect();$db->table('trace_sessions')->where('expires_at <=',gmdate('Y-m-d H:i:s'))->delete();
        CLI::write('Expired traversal sessions removed: '.$db->affectedRows());
        $db->table('sync_cursors')->where('expires_at <=',gmdate('Y-m-d H:i:s'))->delete();
        CLI::write('Expired synchronization cursors removed: '.$db->affectedRows());
        return EXIT_SUCCESS;
    }
}
