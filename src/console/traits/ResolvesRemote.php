<?php

namespace Noo\CraftRemoteSync\console\traits;

use Craft;
use InvalidArgumentException;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\select;
use function Laravel\Prompts\table;
use function Laravel\Prompts\warning;

use Laravel\Prompts\ConfirmPrompt;
use Laravel\Prompts\TextPrompt;
use Noo\CraftRemoteSync\console\Confirmation;
use Noo\CraftRemoteSync\Module;
use Noo\CraftRemoteSync\Process\ProcessRunner;
use Noo\CraftRemoteSync\Process\SymfonyProcessRunner;
use Noo\CraftRemoteSync\Remotes\Connection;
use Noo\CraftRemoteSync\Remotes\Probe;
use Noo\CraftRemoteSync\Remotes\Remote;
use Noo\CraftRemoteSync\Remotes\RemoteInfo;
use Noo\CraftRemoteSync\Remotes\RemoteRegistry;
use RuntimeException;

trait ResolvesRemote
{
    public bool $database = false;

    public bool $files = false;

    public bool $force = false;

    public bool $verbose = false;

    public bool $dryRun = false;

    protected ?ProcessRunner $runner = null;

    protected function processRunner(): ProcessRunner
    {
        return $this->runner ??= new SymfonyProcessRunner();
    }

    protected function t(string $key, array $params = []): string
    {
        return Craft::t('remote-sync', $key, $params);
    }

    /**
     * @return array<string, mixed>
     */
    protected function config(): array
    {
        return Module::$instance->getConfig();
    }

    protected function isInteractive(): bool
    {
        return $this->interactive && stream_isatty(STDIN);
    }

    protected function runsInProduction(): bool
    {
        return Craft::$app->env === 'production';
    }

    protected function resolveRemote(?string $name): ?Remote
    {
        $registry = new RemoteRegistry($this->config());
        $names = $registry->names();

        if ($names === []) {
            error($this->t('errors.no_remotes_configured'));

            return null;
        }

        if ($name !== null) {
            $name = $registry->expandName($name);
        }

        if ($name === null && count($names) === 1) {
            $name = $names[0];
        }

        if ($name === null) {
            $default = $registry->defaultName();

            if ($this->isInteractive()) {
                $name = select(
                    label: $this->t('prompts.remote.label'),
                    options: array_combine($names, $names),
                    default: in_array($default, $names, true) ? $default : $names[0],
                );
            } elseif ($default !== null && $registry->has($default)) {
                $name = $default;
            } else {
                error($this->t('errors.ambiguous_remote', ['names' => implode(', ', $names)]));

                return null;
            }
        }

        try {
            return $registry->get($name);
        } catch (InvalidArgumentException $e) {
            error($e->getMessage());

            return null;
        }
    }

    protected function verifyHostKey(Connection $connection): bool
    {
        info($this->t('spinners.verifying_host'));
        $status = $connection->checkHostKey();

        if ($status === 'ok') {
            return true;
        }

        $hostname = $connection->remote->hostname();

        if ($status === 'changed') {
            error($this->t('errors.host_key_changed', ['host' => $hostname]));

            return false;
        }

        if (!$this->isInteractive()) {
            error($this->t('errors.host_key_unknown_noninteractive', ['host' => $hostname]));

            return false;
        }

        warning($this->t('warnings.unknown_host', ['host' => $hostname]));

        $fingerprints = $connection->hostFingerprints();

        $rows = [];
        foreach (explode("\n", $fingerprints ?? '') as $line) {
            if (preg_match('/^\d+\s+(SHA256:\S+)\s+.*\(([\w-]+)\)$/', trim($line), $matches)) {
                $rows[] = [$matches[2], $matches[1]];
            }
        }

        if ($rows === []) {
            error($this->t('errors.host_fingerprint_missing', ['host' => $hostname]));

            return false;
        }

        table(['Type', 'Fingerprint'], $rows);

        if (!confirm(label: $this->t('prompts.confirm.accept_host_key', ['host' => $hostname]), default: false)) {
            return false;
        }

        info($this->t('spinners.accepting_host_key'));
        $accepted = $connection->acceptHostKey();

        if (!$accepted) {
            error($this->t('errors.host_key_failed'));

            return false;
        }

        info($this->t('info.host_key_accepted', ['host' => $hostname]));

        return true;
    }

    protected function probeRemote(Connection $connection): ?RemoteInfo
    {
        try {
            info($this->t('spinners.probing', ['name' => $connection->remote->name]));
            $info = (new Probe())->run($connection);
            $info->requirePhpBinary($connection->remote);

            return $info;
        } catch (RuntimeException $e) {
            error($e->getMessage());
            info($this->t('info.doctor_hint', ['name' => $connection->remote->name]));

            return null;
        }
    }

    /**
     * The one confirmation before executing a plan. --force answers yes;
     * non-interactive runs without --force stop here; production runs escalate
     * to a typed confirmation.
     */
    protected function confirmPlan(string $label): bool
    {
        if ($this->force) {
            return true;
        }

        if (!$this->isInteractive()) {
            error($this->t('errors.confirmation_required'));

            return false;
        }

        if ($this->runsInProduction()) {
            return $this->confirmWithTypedYes($label.' '.$this->t('prompts.confirm.typed_yes_suffix'));
        }

        return Confirmation::ask(new ConfirmPrompt(label: $label, default: true));
    }

    protected function confirmWithTypedYes(string $label): bool
    {
        return Confirmation::ask(new TextPrompt(
            label: $label,
            placeholder: 'yes',
            required: true,
            validate: fn (string $value) => $value === 'yes' ? null : $this->t('prompts.confirm.validation'),
        ));
    }

}
