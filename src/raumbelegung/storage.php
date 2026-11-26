<?php
declare(strict_types=1);

final class RoomStorage
{
    public function __construct(private readonly string $dir)
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new RuntimeException('Der private Laufzeitordner konnte nicht angelegt werden.');
        }
    }

    public function read(string $name): array
    {
        $json = @file_get_contents($this->dir . '/' . $name . '.json');
        $data = $json === false ? null : json_decode($json, true);
        return is_array($data) ? $data : [];
    }

    public function write(string $name, array $data): void
    {
        $temp = tempnam($this->dir, '.state-');
        if ($temp === false) {
            throw new RuntimeException('Die Laufzeitdatei konnte nicht angelegt werden.');
        }
        try {
            $contents = json_encode($data, JSON_THROW_ON_ERROR);
            if (file_put_contents($temp, $contents) !== strlen($contents) ||
                !rename($temp, $this->dir . '/' . $name . '.json')) {
                throw new RuntimeException('Die Laufzeitdatei konnte nicht gespeichert werden.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    public function lock(string $name, callable $action, bool $wait = true): mixed
    {
        $handle = fopen($this->dir . '/' . $name . '.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException('Die Laufzeitdatei konnte nicht gesperrt werden.');
        }
        try {
            $locked = flock($handle, LOCK_EX | ($wait ? 0 : LOCK_NB), $wouldBlock);
            if (!$locked && $wouldBlock) {
                throw new RoomInputError('Die Anfrage wird gerade geprüft. Bitte versuche es gleich erneut.', 409);
            }
            if (!$locked) {
                throw new RuntimeException('Die Laufzeitdatei konnte nicht gesperrt werden.');
            }
            return $action();
        } finally {
            fclose($handle);
        }
    }
}
