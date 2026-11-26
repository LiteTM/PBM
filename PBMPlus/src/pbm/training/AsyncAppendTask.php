<?php

declare(strict_types=1);

namespace pbm\training;

use pocketmine\scheduler\AsyncTask;
use pocketmine\Server;

final class AsyncAppendTask extends AsyncTask {
    public function __construct(private string $path, private string $data) {}

    public function onRun(): void {
        try {
            $dir = dirname($this->path);
            if (!is_dir($dir)) mkdir($dir, 0777, true);
            $ok = file_put_contents($this->path, $this->data, FILE_APPEND | LOCK_EX);
            $this->setResult($ok === false ? "write returned false" : "");
        } catch (\Throwable $e) {
            $this->setResult($e->getMessage());
        }
    }

    public function onCompletion(): void {
        $error = $this->getResult();
        if (is_string($error) && $error !== "") {
            Server::getInstance()->getLogger()->warning("[PBM+] could not write training data to {$this->path}: $error");
        }
    }
}
