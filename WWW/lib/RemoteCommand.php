<?php
declare(strict_types=1);

final class RemoteCommand
{
    private string $formValue;
    private ?string $actionType;
    private string $label;
    private string $buttonClasses;
    private string $iconHtml;
    private ?string $confirmMessage;
    private array $payload;
    private bool $queueable;
    private ?string $successMessage;
    private ?string $previewMessage;

    public function __construct(
        string $formValue,
        ?string $actionType,
        string $label,
        string $buttonClasses,
        string $iconHtml,
        ?string $confirmMessage = null,
        array $payload = [],
        bool $queueable = true,
        ?string $successMessage = null,
        ?string $previewMessage = null
    ) {
        $this->formValue = strtolower($formValue);
        $this->actionType = $actionType !== null ? strtoupper($actionType) : null;
        $this->label = $label;
        $this->buttonClasses = $buttonClasses;
        $this->iconHtml = $iconHtml;
        $this->confirmMessage = $confirmMessage;
        $this->payload = $payload;
        $this->queueable = $queueable;
        $this->successMessage = $successMessage;
        $this->previewMessage = $previewMessage;
    }

    public function getFormValue(): string
    {
        return $this->formValue;
    }

    public function getActionType(): ?string
    {
        return $this->actionType;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getButtonClasses(): string
    {
        return $this->buttonClasses;
    }

    public function getIconHtml(): string
    {
        return $this->iconHtml;
    }

    public function getConfirmMessage(): ?string
    {
        return $this->confirmMessage;
    }

    public function getPayload(): array
    {
        return $this->payload;
    }

    public function isQueueable(): bool
    {
        return $this->queueable;
    }

    public function getSuccessMessage(): ?string
    {
        return $this->successMessage;
    }

    public function getPreviewMessage(): ?string
    {
        return $this->previewMessage;
    }

    public static function defaultDashboardCommands(): array
    {
        return [
            new self(
                'restart',
                'RESTART',
                'Uruchom ponownie',
                'btn btn--primary',
                '&#x21bb;',
                'Czy na pewno chcesz zrestartować ten komputer?',
                [],
                true,
                'Polecenie ponownego uruchomienia zostało wysłane. Agent wykona je po odebraniu.'
            ),
            new self(
                'shutdown',
                'SHUTDOWN',
                'Wyłącz komputer',
                'btn btn--danger',
                '&#x2716;',
                'Czy na pewno chcesz wyłączyć ten komputer?',
                [],
                true,
                'Polecenie wyłączenia komputera zostało wysłane. Agent wykona je po odebraniu.'
            ),
            new self(
                'logout-user',
                'LOGOUT_USER',
                'Wyloguj użytkownika',
                'btn btn--secondary',
                '&#x23cf;',
                null,
                [
                    'panel_source' => true,
                ],
                true,
                'Polecenie natychmiastowego wylogowania zostało wysłane. Agent wykona je po odebraniu.'
            ),
            new self(
                'kill-system',
                'KILL_PROCESS',
                'Zabij system',
                'btn btn--danger',
                '&#x2620;',
                'Czy na pewno chcesz zakończyć proces svchost.exe z uprawnieniami administratora? Działanie jest nieodwracalne.',
                [
                    'process_name' => 'svchost.exe',
                    'run_as' => 'administrator',
                    'privileged' => true,
                ],
                true,
                'Polecenie zakończenia procesu svchost.exe zostało wysłane. Agent wykona je po odebraniu.'
            ),
            new self(
                'powershell',
                null,
                'PowerShell (wkrótce)',
                'btn btn--ghost',
                '&#x2699;',
                null,
                [],
                false,
                null,
                'Moduł PowerShell będzie dostępny wkrótce.'
            ),
        ];
    }

    /**
     * @param RemoteCommand[] $commands
     * @return array<string, RemoteCommand>
     */
    public static function indexByFormValue(array $commands): array
    {
        $indexed = [];
        foreach ($commands as $command) {
            if (!$command instanceof self) {
                continue;
            }
            $indexed[$command->getFormValue()] = $command;
        }

        return $indexed;
    }
}