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
        return $this->defaults->withWorkspace($settings['approved_databases'], $settings['backup_directory'], $settings['display_timezone']);
    }

    public function scope(): array
    {
        $metadata = $this->defaults->get('DB_DATABASE');
        $names = $this->defaults->managedDatabases();
        return array_values(array_filter($names, static fn (string $name): bool =>
            DatabaseCatalog::permitted($name, $names, $metadata)));
    }

    public function save(array $approved, string $directory, string $timezone, string $revision, string $userId): bool
    {
        $scope = $this->scope();
        foreach ($approved as $name) {
            if (!is_string($name) || !in_array($name, $scope, true)) {
                throw new DomainException('Choose databases from the configured scope.');
            }
        }
        if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new DomainException('Choose a valid display timezone.');
        }
        $values = [
            'approved_databases' => array_values(array_intersect($scope, $approved)),
            'backup_directory' => BackupPath::directory($directory),
            'display_timezone' => $timezone,
        ];
        // Preserve the drive separator when saving a drive-root destination.
        if (strlen($values['backup_directory']) === 2) {
            $values['backup_directory'] .= '\\';
        }

        $this->pdo->beginTransaction();
        try {
            $previous = $this->read(true);
            if ($revision !== (string) $previous['revision']) {
                throw new DomainException('Configuration changed since you opened this page. Refresh it and try again.');
            }
            $nextRevision = $previous['revision'] + 1;
            unset($previous['revision']);
            if ($previous === $values) {
                $this->pdo->commit();
                return false;
            }

            $statement = $this->pdo->prepare('UPDATE dbo.workspace_settings SET revision = ?, approved_databases = ?,
                backup_directory = ?, display_timezone = ? WHERE id = 1');
            $statement->execute([$nextRevision, json_encode($values['approved_databases'], JSON_THROW_ON_ERROR),
                $values['backup_directory'], $timezone]);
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
        $statement = $this->pdo->query('SELECT revision, approved_databases, backup_directory, display_timezone
            FROM dbo.workspace_settings' . $hint . ' WHERE id = 1');
        $row = $statement->fetch();
        $statement->closeCursor();
        if ($row === false) {
            throw new RuntimeException('Workspace settings have not been installed.');
        }
        $scope = $this->scope();
        $saved = $row['approved_databases'] === null ? $scope : json_decode($row['approved_databases'], true, flags: JSON_THROW_ON_ERROR);
        return [
            'revision' => (int) $row['revision'],
            'approved_databases' => array_values(array_intersect($scope, $saved)),
            'backup_directory' => $row['backup_directory'] ?? $this->defaults->get('BACKUP_DIRECTORY'),
            'display_timezone' => $row['display_timezone'] ?? $this->defaults->get('APP_TIMEZONE', 'Asia/Kolkata'),
        ];
    }
}
