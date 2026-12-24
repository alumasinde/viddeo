<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * Runs ordered SQL migration files from database/migrations.
 * Each file may contain several statements separated by a line with ";".
 */
final class Migrator
{
    public function __construct(private Database $db, private string $path)
    {
    }

    /** @return list<string> applied migration names */
    public function migrate(?callable $output = null): array
    {
        $this->ensureTable();
        $applied = array_column($this->db->fetchAll('SELECT migration FROM migrations'), 'migration');
        $batch = (int) $this->db->fetchValue('SELECT COALESCE(MAX(batch), 0) FROM migrations') + 1;
        $ran = [];
        foreach ($this->files() as $name => $file) {
            if (in_array($name, $applied, true)) {
                continue;
            }
            $output && $output("Migrating: {$name}");
            foreach ($this->statements((string) file_get_contents($file)) as $statement) {
                $this->db->pdo()->exec($statement);
            }
            $this->db->insert('migrations', ['migration' => $name, 'batch' => $batch, 'applied_at' => now()]);
            $ran[] = $name;
        }
        return $ran;
    }

    public function fresh(): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->db->fetchAll('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"') as $row) {
            $table = (string) array_values($row)[0];
            $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** @return array<string, string> */
    public function files(): array
    {
        $files = [];
        foreach (glob(rtrim($this->path, '/') . '/*.sql') ?: [] as $file) {
            $files[basename($file, '.sql')] = $file;
        }
        ksort($files);
        return $files;
    }

    /** @return list<string> */
    public function statements(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        return array_values(array_filter(array_map('trim', preg_split('/;\s*$/m', $sql) ?: []), fn ($s) => $s !== ''));
    }

    private function ensureTable(): void
    {
        $this->db->pdo()->exec('CREATE TABLE IF NOT EXISTS migrations (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            migration VARCHAR(191) NOT NULL UNIQUE,
            batch INT UNSIGNED NOT NULL,
            applied_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
}
