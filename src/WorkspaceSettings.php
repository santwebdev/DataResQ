<?php
declare(strict_types=1);

namespace DataResQ;

use DateTimeZone;
use DomainException;
use PDO;
use RuntimeException;
use Throwable;

final class WorkspaceSettings
{
    public function __construct(private PDO $pdo, private Config $defaults) {}

    public function load(): array
    {
        return $this->read(false);
    }

    public function effective(array $settings): Config
    {
        return $this->defaults->withWorkspace($settings['approved_databases'], $settings['backup_directory'],
            $settings['display_timezone'], $settings['scheduled_databases']);
    }

    public function approvalCandidates(array $approved): array
    {
        $databases = (new DatabaseCatalog($this->pdo, $this->defaults))->discover();
        $discovered = array_column($databases, 'name');
        // Keep existing approvals manageable if the source becomes unavailable.
        foreach (array_diff($approved, $discovered) as $name) {
            $databases[] = ['name' => $name, 'state_desc' => null, 'is_read_only' => null, 'recovery_model_desc' => null];
        }
        return $databases;
    }

    public function save(array $approved, string $directory, string $timezone, string $revision, string $userId,
        array $scheduled = []): bool
    {
        if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new DomainException('Choose a valid display timezone.');
        }
        $directory = BackupPath::directory($directory);
        // Preserve the drive separator when saving a drive-root destination.
        if (strlen($directory) === 2) {
            $directory .= '\\';
        }

        $this->pdo->beginTransaction();
        try {
            $previous = $this->read(true);
            if ($revision !== (string) $previous['revision']) {
                throw new DomainException('Configuration changed since you opened this page. Refresh it and try again.');
            }
            $candidates = $this->approvalCandidates($previous['approved_databases']);
            $available = array_column($candidates, 'name');
            foreach ($approved as $name) {
                if (!is_string($name) || !in_array($name, $available, true)) {
                    throw new DomainException('Choose databases shown in Configuration. Refresh the list if it has changed.');
                }
            }
            $full = array_column(array_filter($candidates, static fn (array $row): bool => $row['recovery_model_desc'] === 'FULL'), 'name');
            foreach ($scheduled as $name) {
                if (!is_string($name) || !in_array($name, $approved, true)
                    || (!in_array($name, $full, true) && !in_array($name, $previous['scheduled_databases'], true))) {
                    throw new DomainException('Enable scheduled protection only for approved databases using FULL recovery.');
                }
            }
            $names = array_unique($approved);
            sort($names, SORT_STRING);
            $scheduled = array_unique($scheduled);
            sort($scheduled, SORT_STRING);
            $values = ['approved_databases' => $names, 'scheduled_databases' => $scheduled,
                'backup_directory' => $directory, 'display_timezone' => $timezone];
            $nextRevision = $previous['revision'] + 1;
            unset($previous['revision']);
            if ($previous === $values) {
                $this->pdo->commit();
                return false;
            }

            $statement = $this->pdo->prepare('UPDATE dbo.workspace_settings SET revision = ?, approved_databases = ?,
                backup_directory = ?, display_timezone = ?, scheduled_databases = ? WHERE id = 1');
            $statement->execute([$nextRevision, json_encode(['names' => $names], JSON_THROW_ON_ERROR),
                $values['backup_directory'], $timezone, json_encode($scheduled, JSON_THROW_ON_ERROR)]);
            $statement->closeCursor();
            $statement = $this->pdo->prepare('INSERT INTO dbo.settings_audit (revision, changed_by, previous_values, new_values)
                VALUES (?, ?, ?, ?)');
            $statement->execute([$nextRevision, $userId, json_encode($previous, JSON_THROW_ON_ERROR), json_encode($values, JSON_THROW_ON_ERROR)]);
            $statement->closeCursor();
            $this->pdo->commit();
            return true;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    public function audit(): array
    {
        $statement = $this->pdo->query('SELECT TOP (50) a.*, u.name AS user_name FROM dbo.settings_audit a
            JOIN dbo.users u ON u.id = a.changed_by ORDER BY a.revision DESC');
        $rows = $statement->fetchAll();
        $statement->closeCursor();
        foreach ($rows as &$row) {
            $row['previous_values'] = json_decode($row['previous_values'], true, flags: JSON_THROW_ON_ERROR);
            $row['new_values'] = json_decode($row['new_values'], true, flags: JSON_THROW_ON_ERROR);
        }
        return $rows;
    }

    private function read(bool $lock): array
    {
        $hint = $lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '';
        $statement = $this->pdo->query('SELECT revision, approved_databases, backup_directory, display_timezone, scheduled_databases
            FROM dbo.workspace_settings' . $hint . ' WHERE id = 1');
        $row = $statement->fetch();
        $statement->closeCursor();
        if ($row === false) {
            throw new RuntimeException('Workspace settings have not been installed.');
        }
        $approved = $this->readApprovals($row['approved_databases']);
        return [
            'revision' => (int) $row['revision'],
            'approved_databases' => $approved,
            'scheduled_databases' => array_values(array_intersect($approved,
                json_decode($row['scheduled_databases'] ?? '[]', true, flags: JSON_THROW_ON_ERROR))),
            'backup_directory' => $row['backup_directory'] ?? $this->defaults->get('BACKUP_DIRECTORY'),
            'display_timezone' => $row['display_timezone'] ?? $this->defaults->get('APP_TIMEZONE', 'Asia/Kolkata'),
        ];
    }

    private function readApprovals(?string $value): array
    {
        $saved = $value === null ? null : json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        if (isset($saved['names'])) {
            $approved = $saved['names'];
        } else {
            // Legacy approval lists were restricted by MANAGED_DATABASES.
            $initial = $this->defaults->initialDatabaseApprovals();
            $approved = $saved === null ? $initial : array_intersect($initial, $saved);
        }
        $metadata = $this->defaults->get('DB_DATABASE');
        $approved = array_filter($approved, static fn (string $name): bool => DatabaseCatalog::isUserDatabase($name, $metadata));
        sort($approved, SORT_STRING);
        return $approved;
    }
}
