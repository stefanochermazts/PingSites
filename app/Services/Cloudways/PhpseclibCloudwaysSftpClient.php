<?php

namespace App\Services\Cloudways;

use phpseclib3\Net\SFTP;
use Throwable;

class PhpseclibCloudwaysSftpClient implements CloudwaysSftpClient
{
    public function connect(string $host, int $port, string $username, string $password): CloudwaysSftpSession
    {
        $timeout = (int) config('cloudways.ssh_timeout', 10);

        try {
            $sftp = new SFTP($host, $port, $timeout > 0 ? $timeout : 10);
            if (! $sftp->login($username, $password)) {
                throw new CloudwaysException('Login SFTP Cloudways non riuscito.');
            }
        } catch (CloudwaysException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new CloudwaysException('Connessione SFTP Cloudways non riuscita.', 0, $exception);
        }

        return new PhpseclibCloudwaysSftpSession($sftp);
    }
}
