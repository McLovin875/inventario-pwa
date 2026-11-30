<?php

declare(strict_types=1);

namespace App\Lib;

use Google\Client;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;

/**
 * GoogleDriveService - Wrapper para Google Drive API
 * 
 * Maneja upload, delete y gets de archivos en Google Drive.
 */
class GoogleDriveService {

    private const MAX_FILE_ID_LENGTH = 50;
    private const MIN_BINARY_LENGTH = 1;

    private Client $client;
    private Drive $service;
    private string $folderId;

    /**
     * @throws ValidationException Si las credenciales no están configuradas
     */
    public function __construct() {
        $clientId = $_ENV['GOOGLE_CLIENT_ID'] ?? '';
        $clientSecret = $_ENV['GOOGLE_CLIENT_SECRET'] ?? '';
        $redirectUri = $_ENV['GOOGLE_REDIRECT_URI'] ?? '';
        $this->folderId = $_ENV['GOOGLE_DRIVE_FOLDER_ID'] ?? '';

        if (empty($clientId) || empty($clientSecret)) {
            $context = ['clientId_set' => !empty($clientId)];
            Logger::error('GDS::__construct: faltan credenciales', $context);
            throw new ValidationException('Credenciales no configuradas');
        }

        $this->client = new Client();
        $this->client->setClientId($clientId);
        $this->client->setClientSecret($clientSecret);
        $this->client->setRedirectUri($redirectUri);
        $this->client->addScope(Drive::DRIVE_FILE);

        // Forzar acceso offline para obtener refresh_token
        $this->client->setAccessType('offline');
        $this->client->setPrompt('consent');

        $tokenPath = __DIR__ . '/../../token.json';
        if (file_exists($tokenPath)) {
            $token = json_decode(file_get_contents($tokenPath), true);
            // El token debe ser un array con al menos la clave access_token
            if (is_array($token) && array_key_exists('access_token', $token)) {
                $this->client->setAccessToken($token);
                // Si el token está expirado y tiene refresh_token, renovarlo
                if ($this->client->isAccessTokenExpired()) {
                    $refreshToken = $this->client->getRefreshToken();
                    if ($refreshToken) {
                        $newToken = $this->client->fetchAccessTokenWithRefreshToken($refreshToken);
                        // IMPORTANTE: Fusionar con el token viejo para no perder el refresh_token
                        // ya que Google solo lo envía la primera vez.
                        $completeToken = array_merge($token, $newToken);
                        file_put_contents($tokenPath, json_encode($completeToken));
                        $this->client->setAccessToken($completeToken);
                    } else {
                        Logger::warning('GDS::__construct', 'Token expirado sin refresh_token. Re-autenticación requerida.');
                    }
                }
            } else {
                Logger::warning('GDS::__construct', 'Formato de token.json no válido.');
            }
        }

        $this->service = new Drive($this->client);
    }

    /**
     * @param string $filePath Ruta del archivo local
     * @param string $name Nombre en Drive
     * @return array
     */
    public function upload(string $filePath, string $name): array {
        if (!file_exists($filePath)) {
            Logger::error('GDS::upload: archivo no existe', ['path' => $filePath]);
            throw new ValidationException('Archivo no existe');
        }

        $fileMetadata = new DriveFile();
        $fileMetadata->setName($name);

        if (!empty($this->folderId)) {
            $fileMetadata->setParents([$this->folderId]);
        }

        $content = file_get_contents($filePath);
        $mimeType = $this->getMimeType($name);

        $result = $this->service->files->create(
            $fileMetadata,
            [
                'data' => $content,
                'mimeType' => $mimeType,
                'uploadType' => 'multipart',
                'fields' => 'id,name,webViewLink'
            ]
        );

        // Hacer el archivo público
        $this->setPublicPermission($result->id);

        return [
            'file_id' => $result->id,
            'web_view_link' => $result->webViewLink,
            'name' => $result->name
        ];
    }

    /**
     * @param string $binaryData Datos binarios
     * @param string $name Nombre del archivo
     * @return array
     */
    public function uploadBinary(string $binaryData, string $name): array {
        if (strlen($binaryData) < self::MIN_BINARY_LENGTH) {
            Logger::error('GDS::uploadBinary: datos vacíos', ['name' => $name]);
            throw new ValidationException('Datos binarios vacios');
        }

        $fileMetadata = new DriveFile();
        $fileMetadata->setName($name);

        if (!empty($this->folderId)) {
            $fileMetadata->setParents([$this->folderId]);
        }

        $mimeType = $this->getMimeType($name);

        $result = $this->service->files->create(
            $fileMetadata,
            [
                'data' => $binaryData,
                'mimeType' => $mimeType,
                'uploadType' => 'multipart',
                'fields' => 'id,name,webViewLink,webContentLink,thumbnailLink'
            ]
        );

        // Hacer el archivo público para que el frontend pueda mostrarlo en <img>
        $this->setPublicPermission($result->id);

        return [
            'file_id' => $result->id,
            'web_view_link' => $result->webViewLink,
            'name' => $result->name
        ];
    }

    /**
     * @param string $fileId ID del archivo en Drive
     * @return bool
     */
    public function delete(string $fileId): bool {
        if (!$this->isValidFileId($fileId)) {
            Logger::error('GDS::delete: fileId inválido', ['fileId' => $fileId]);
            throw new ValidationException('FileId invalido');
        }

        $this->service->files->delete($fileId);
        return true;
    }

    /**
     * @param string $fileId ID del archivo
     * @return array
     */
    public function get(string $fileId): array {
        if (!$this->isValidFileId($fileId)) {
            Logger::error('GDS::get: fileId inválido', ['fileId' => $fileId]);
            throw new ValidationException('FileId invalido');
        }

        $file = $this->service->files->get($fileId, [
            'fields' => 'id,name,webViewLink,mimeType,size,createdTime'
        ]);

        return [
            'file_id' => $file->id,
            'name' => $file->name,
            'web_view_link' => $file->webViewLink,
            'mime_type' => $file->mimeType,
            'size' => $file->size,
            'created_time' => $file->createdTime
        ];
    }

    /**
     * Establece permisos de lectura pública en un archivo de Drive.
     * Necesario para que el frontend pueda mostrar la imagen en un <img> sin autenticación.
     */
    private function setPublicPermission(string $fileId): void
    {
        $permission = new \Google\Service\Drive\Permission();
        $permission->setType('anyone');
        $permission->setRole('reader');
        $this->service->permissions->create($fileId, $permission);
    }

    private function isValidFileId(string $fileId): bool {
        return !empty($fileId) && strlen($fileId) <= self::MAX_FILE_ID_LENGTH;
    }

    private function getMimeType(string $filename): string {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return match($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            default => 'application/octet-stream'
        };
    }

    /**
     * @return string
     */
    public function getAuthUrl(): string {
        // access_type=offline y prompt=consent ya configurados en el constructor
        return $this->client->createAuthUrl();
    }

    /**
     * @param string $authCode
     */
    public function saveToken(string $authCode): void {
        $token = $this->client->fetchAccessTokenWithAuthCode($authCode);
        $jsonToken = json_encode($token);

        if ($jsonToken === false) {
            Logger::error('GDS::saveToken: error al codificar token');
            throw new ValidationException('Error al codificar token');
        }

        $written = file_put_contents(__DIR__ . '/../../token.json', $jsonToken);

        if ($written === false) {
            Logger::error('GDS::saveToken: error al guardar token');
            throw new ValidationException('Error al guardar token');
        }
    }
}