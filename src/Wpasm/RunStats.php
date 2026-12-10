<?php

declare(strict_types=1);

namespace WpasmPhp\Wpasm;

/** Measurements of one emulated request. */
final class RunStats
{
    public int $instructions = 0;
    public int $startupInstructions = 0;
    public float $startupSeconds = 0.0;
    public float $loadSeconds = 0.0;
    public float $runSeconds = 0.0;
    public float $dbWaitSeconds = 0.0;
    public int $peakMemory = 0;
    public int $guestResidentBytes = 0;
    public string $haltReason = '';
    public bool $emulated = false;

    public function report(): string
    {
        if (!$this->emulated) {
            return "static file (no emulation)\n";
        }
        return sprintf(
            "instructions: %d (%.2f M/s), startup %d instr / %.3f s, run %.3f s (db wait %.3f s), load %.3f s, PHP peak %.1f MiB, guest resident %.1f MiB, halt: %s\n",
            $this->instructions,
            $this->runSeconds > 0 ? $this->instructions / $this->runSeconds / 1e6 : 0,
            $this->startupInstructions,
            $this->startupSeconds,
            $this->runSeconds,
            $this->dbWaitSeconds,
            $this->loadSeconds,
            $this->peakMemory / 1048576,
            $this->guestResidentBytes / 1048576,
            $this->haltReason,
        );
    }
}
