<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/common.php';
require_once __DIR__ . '/../libs/local.php';

class MySQL extends IPSModuleStrict
{
    use MySQL\StubsCommonLib;
    use MySQLLocalLib;

    public function __construct(int $InstanceID)
    {
        parent::__construct($InstanceID);

        $this->CommonConstruct(__DIR__);
    }

    public function __destruct()
    {
        $this->CommonDestruct();
    }

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('server', '');
        $this->RegisterPropertyInteger('port', 3306);
        $this->RegisterPropertyString('user', '');
        $this->RegisterPropertyString('password', '');
        $this->RegisterPropertyString('database', '');

        $this->RegisterAttributeString('UpdateInfo', json_encode([]));
        $this->RegisterAttributeString('ModuleStats', json_encode([]));

        $this->InstallVarProfiles(false);
    }

    private function CheckModuleConfiguration()
    {
        $r = [];

        $server = $this->ReadPropertyString('server');
        if ($server == '') {
            $this->SendDebug(__FUNCTION__, '"server" is missing', 0);
            $r[] = $this->Translate('Server must be specified');
        }

        $user = $this->ReadPropertyString('user');
        if ($user == '') {
            $this->SendDebug(__FUNCTION__, '"user" is missing', 0);
            $r[] = $this->Translate('User must be specified');
        }

        $password = $this->ReadPropertyString('password');
        if ($password == '') {
            $this->SendDebug(__FUNCTION__, '"password" is missing', 0);
            $r[] = $this->Translate('Password must be specified');
        }

        $database = $this->ReadPropertyString('database');
        if ($database == '') {
            $this->SendDebug(__FUNCTION__, '"database" is missing', 0);
            $r[] = $this->Translate('Database must be specified');
        }

        return $r;
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->MaintainReferences();

        if ($this->CheckPrerequisites() != false) {
            $this->MaintainStatus(self::$IS_INVALIDPREREQUISITES);
            return;
        }

        if ($this->CheckUpdate() != false) {
            $this->MaintainStatus(self::$IS_UPDATEUNCOMPLETED);
            return;
        }

        if ($this->CheckConfiguration() != false) {
            $this->MaintainStatus(self::$IS_INVALIDCONFIG);
            return;
        }

        $this->MaintainStatus(IS_ACTIVE);
    }

    private function GetFormElements()
    {
        $formElements = $this->GetCommonFormElements('MySQL');

        if ($this->GetStatus() == self::$IS_UPDATEUNCOMPLETED) {
            return $formElements;
        }

        $formElements[] = [
            'name'    => 'server',
            'type'    => 'ValidationTextBox',
            'caption' => 'Server',
        ];
        $formElements[] = [
            'name'    => 'port',
            'type'    => 'NumberSpinner',
            'minimum' => 0,
            'caption' => 'Port',
        ];
        $formElements[] = [
            'name'    => 'user',
            'type'    => 'ValidationTextBox',
            'caption' => 'User',
        ];
        $formElements[] = [
            'name'    => 'password',
            'type'    => 'PasswordTextBox',
            'caption' => 'Password'
        ];
        $formElements[] = [
            'name'    => 'database',
            'type'    => 'ValidationTextBox',
            'caption' => 'Database',
        ];

        return $formElements;
    }

    private function GetFormActions()
    {
        $formActions = [];

        if ($this->GetStatus() == self::$IS_UPDATEUNCOMPLETED) {
            $formActions[] = $this->GetCompleteUpdateFormAction();

            $formActions[] = $this->GetInformationFormItem();
            $formActions[] = $this->GetReferencesFormAction();

            return $formActions;
        }

        $formActions[] = [
            'type'    => 'Button',
            'caption' => 'Test connection',
            'onClick' => 'IPS_RequestAction(' . $this->InstanceID . ', "TestConnection", "");',
        ];

        $formActions[] = [
            'type'     => 'ExpansionPanel',
            'caption'  => 'Expert area',
            'expanded' => false,
            'items'    => [
                $this->GetInformationFormItem(),
            ],
        ];

        $formActions[] = $this->GetReferencesFormAction();

        return $formActions;
    }

    public function RequestAction(string $ident, mixed $value): void
    {
        if ($this->CommonRequestAction($ident, $value)) {
            return;
        }
        switch ($ident) {
            case 'TestConnection':
                $this->TestConnection();
                break;
            default:
                $this->SendDebug(__FUNCTION__, 'invalid ident ' . $ident, 0);
                break;
        }
    }

    private function TestConnection()
    {
        // UNIX_TIMESTAMP() ist unabhängig von der Zeitzone der Datenbank-Session
        $rows = $this->ExecuteSimple('select UNIX_TIMESTAMP() as now');
        if (is_array($rows) && isset($rows[0]->now)) {
            $now = (int) $rows[0]->now;
            $tstamp = date('d.m.Y H:i:s', $now);
            $msg = sprintf($this->Translate('Current timestamp on database server is %s'), $tstamp);
            $n = $now - time();
            if (abs($n) > 1) {
                $msg .= ', ' . sprintf($this->Translate('differs from local time by %d seconds'), $n);
            }
            $this->PopupMessage($msg);
            $this->MaintainStatus(IS_ACTIVE);
        } else {
            $this->MaintainStatus(self::$IS_INVALIDCONFIG);
        }
    }

    public function Open(): mysqli|false
    {
        $server = $this->ReadPropertyString('server');
        $port = $this->ReadPropertyInteger('port');
        $user = $this->ReadPropertyString('user');
        $password = $this->ReadPropertyString('password');
        $database = $this->ReadPropertyString('database');

        $this->SendDebug(__FUNCTION__, 'open database ' . $database . '@' . $server . ':' . $port . '(user=' . $user . ')', 0);

        // seit PHP 8.1 wirft mysqli im Fehlerfall standardmäßig eine mysqli_sql_exception
        try {
            $dbHandle = new mysqli($server, $user, $password, $database, $port);
            $err = $dbHandle->connect_errno ? $dbHandle->connect_error : '';
        } catch (mysqli_sql_exception $e) {
            $err = $e->getMessage();
        }
        if ($err != '') {
            $this->SendDebug(__FUNCTION__, " => can't open database: " . $err, 0);
            echo "can't open database " . $database . '@' . $server . ': ' . $err . "\n";

            return false;
        }

        $this->SendDebug(__FUNCTION__, ' => dbHandle=' . print_r($dbHandle, true), 0);

        return $dbHandle;
    }

    public function Close(object $dbHandle): bool
    {
        if ($dbHandle instanceof mysqli == false) {
            echo "unable to close database: invalid database-handle\n";

            return false;
        }

        try {
            $ok = $dbHandle->close();
        } catch (mysqli_sql_exception|Error $e) {
            $this->SendDebug(__FUNCTION__, ' => unable to close: ' . $e->getMessage(), 0);
            $ok = false;
        }
        if ($ok == false) {
            echo "unable to close database\n";

            return false;
        }

        return true;
    }

    public function ExecuteSimple(string $statement): array|bool
    {
        $dbHandle = $this->Open();
        if ($dbHandle == false) {
            return false;
        }

        $ret = $this->Query($dbHandle, $statement);

        $this->Close($dbHandle);

        return $ret;
    }

    public function Query(object $dbHandle, string $statement): array|bool
    {
        if ($dbHandle instanceof mysqli == false) {
            echo 'unable to execute statement "' . $statement . "\": invalid database-handle\n";

            return false;
        }

        $server = $this->ReadPropertyString('server');
        $database = $this->ReadPropertyString('database');

        $this->SendDebug(__FUNCTION__, 'query "' . $statement . '" on ' . $database . '@' . $server, 0);

        // seit PHP 8.1 wirft mysqli im Fehlerfall standardmäßig eine mysqli_sql_exception
        try {
            $res = $dbHandle->query($statement);
            $err = $res === false ? $dbHandle->error : '';
        } catch (mysqli_sql_exception|Error $e) {
            $res = false;
            $err = $e->getMessage();
        }
        if ($res === false) {
            $this->SendDebug(__FUNCTION__, ' => unable to query: ' . $err, 0);
            echo 'unable to execute statement "' . $statement . '": ' . $err . "\n";

            return false;
        }

        // update / insert / delete o. ä.
        if ($res === true) {
            return true;
        }

        $this->SendDebug(__FUNCTION__, ' => got ' . $res->num_rows . ' rows', 0);

        $rows = [];
        while (is_object($row = $res->fetch_object())) {
            $rows[] = $row;
        }
        $res->close();

        return $rows;
    }
}
