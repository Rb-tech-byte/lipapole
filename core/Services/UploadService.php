<?php
namespace Core\Services;

/**
 * UploadService handles file uploads and file management for the system.
 */
class UploadService {
    /**
     * Upload a profile image for a user.
     */
    public static function uploadProfileImage($file, $user_id) {
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return ['success' => false, 'message' => 'Invalid or failed file upload'];
        }

        $upload_dir = ROOT_PATH . 'uploads/profiles/';
        if (!file_exists($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        $mimeMap = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/gif'  => 'gif',
            'image/webp' => 'webp',
        ];
        $max_size = 2 * 1024 * 1024; // 2MB

        if ((int)$file['size'] > $max_size) {
            return ['success' => false, 'message' => 'File size must be less than 2MB'];
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime_type = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!isset($mimeMap[$mime_type]) || @getimagesize($file['tmp_name']) === false) {
            return ['success' => false, 'message' => 'Invalid image file type'];
        }

        $extension = $mimeMap[$mime_type];
        $uid = (int)$user_id;
        $filename = 'profile_' . $uid . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $extension;
        $filepath = $upload_dir . $filename;

        if (move_uploaded_file($file['tmp_name'], $filepath)) {
            return ['success' => true, 'filename' => 'uploads/profiles/' . $filename];
        }

        return ['success' => false, 'message' => 'Failed to upload file'];
    }

    /**
     * Delete a file strictly confined inside the uploads directory.
     */
    public static function deleteFile($relative_path) {
        if (!$relative_path || !is_string($relative_path)) {
            return false;
        }
        $uploadsRoot = realpath(UPLOADS_PATH);
        if ($uploadsRoot === false) {
            return false;
        }
        $target = realpath(ROOT_PATH . ltrim($relative_path, '/\\'));
        if ($target === false || !str_starts_with($target, $uploadsRoot . DIRECTORY_SEPARATOR) || !is_file($target)) {
            return false;
        }
        return unlink($target);
    }

    /**
     * Get the profile image path for a user.
     */
    public static function getProfileImage($user_id) {
        try {
            $conn = getDBConnection();
            $stmt = $conn->prepare("SELECT profile_image FROM users WHERE user_id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows > 0) {
                $row = $result->fetch_assoc();
                $stmt->close();
                return $row['profile_image'];
            }

            $stmt->close();
            return null;
        } catch (\Exception $e) {
            return null;
        }
    }
}
