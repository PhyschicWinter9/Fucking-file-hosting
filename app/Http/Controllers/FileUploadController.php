<?php

namespace App\Http\Controllers;

use App\Services\FileService;
use App\Services\ChunkedUploadService;
use App\Services\PrivacyManager;
use App\Services\FileValidationService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class FileUploadController extends Controller
{
    private FileService $fileService;
    private ChunkedUploadService $chunkedUploadService;
    private PrivacyManager $privacyManager;
    private FileValidationService $fileValidationService;

    public function __construct(
        FileService $fileService,
        ChunkedUploadService $chunkedUploadService,
        PrivacyManager $privacyManager,
        FileValidationService $fileValidationService
    ) {
        $this->fileService = $fileService;
        $this->chunkedUploadService = $chunkedUploadService;
        $this->privacyManager = $privacyManager;
        $this->fileValidationService = $fileValidationService;
    }

    /**
     * Display the main upload interface.
     *
     * Requirements: 1.1 - Display large drag-and-drop upload area as primary interface
     */
    public function index(Request $request): Response
    {
        // Apply privacy protection
        $this->privacyManager->preventLogging();

        return Inertia::render('Upload/Index', [
            'maxFileSize' => $this->getMaxFileSize(),
            'chunkThreshold' => 26214400, // 25MB threshold for chunked uploads (Cloudflare compatibility)
            'chunkSize' => config('filehosting.chunk_size', 2097152), // Get chunk size from config
            'supportedFormats' => $this->getSupportedFormats(),
            'privateServiceActive' => $request->get('private_service_active', false),
            'privateServiceMessage' => $request->get('private_service_message', ''),
        ]);
    }

    /**
     * Handle single file upload.
     *
     * Requirements: 1.3, 1.4, 1.5 - Upload without login, provide secure URL, show progress
     */
    public function upload(Request $request): JsonResponse
    {
        try {
            // Apply privacy protection
            $this->privacyManager->sanitizeRequest($request);

            // Validate the upload request
            $validator = $this->validateUploadRequest($request);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'error' => [
                        'code' => 'VALIDATION_ERROR',
                        'message' => 'Invalid upload request',
                        'details' => $validator->errors()->toArray()
                    ]
                ], 422);
            }

            $file = $request->file('file');
            $expirationDays = $request->input('expiration_days');

            // Validate file security and content
            $validation = $this->fileValidationService->validateFile($file);
            if (!$validation['valid']) {
                return response()->json([
                    'success' => false,
                    'error' => [
                        'code' => 'FILE_VALIDATION_FAILED',
                        'message' => 'File validation failed',
                        'details' => $validation['errors']
                    ]
                ], 422);
            }

            // Check if file requires chunked upload
            if (ChunkedUploadService::requiresChunkedUpload($file->getSize())) {
                return response()->json([
                    'success' => false,
                    'error' => [
                        'code' => 'USE_CHUNKED_UPLOAD',
                        'message' => 'File is too large for single upload. Use chunked upload instead.',
                        'details' => [
                            'file_size' => $file->getSize(),
                            'threshold' => 26214400,
                            'suggested_chunk_size' => ChunkedUploadService::calculateOptimalChunkSize($file->getSize())
                        ]
                    ]
                ], 413);
            }

            // Check for duplicates before storing
            $duplicateCheck = $this->fileService->checkForDuplicate($file);
            $isDuplicate = $duplicateCheck['is_duplicate'];

            // Store the file (will return existing file if duplicate)
            $fileModel = $this->fileService->store($file, $expirationDays);

            // Log privacy-compliant action
            $this->privacyManager->createPrivacyLog($isDuplicate ? 'duplicate_file_accessed' : 'file_uploaded', [
                'file_id' => $fileModel->file_id,
                'file_size' => $fileModel->file_size,
                'mime_type' => $fileModel->mime_type,
                'is_duplicate' => $isDuplicate,
            ]);

            return response()->json([
                'success' => true,
                'data' => [
                    'file_id' => $fileModel->file_id,
                    'original_name' => $fileModel->original_name,
                    'file_size' => $fileModel->file_size,
                    'human_size' => $fileModel->getHumanFileSize(),
                    'mime_type' => $fileModel->mime_type,
                    'download_url' => $fileModel->getDownloadUrl(),
                    'preview_url' => $fileModel->getPreviewUrl(),
                    'info_url' => $fileModel->getInfoUrl(),
                    'expires_at' => $fileModel->expires_at?->toISOString(),
                    'created_at' => $fileModel->created_at->toISOString(),
                    'is_duplicate' => $isDuplicate,
                    'space_saved' => $isDuplicate ? $duplicateCheck['space_saved'] ?? 0 : 0,
                    'delete_token' => $fileModel->delete_token,
                ]
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Validation failed',
                    'details' => $e->errors()
                ]
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'UPLOAD_ERROR',
                    'message' => 'Failed to upload file',
                    'details' => [
                        'error' => $e->getMessage()
                    ]
                ]
            ], 500);
        }
    }    /**

     * Handle chunked file upload initialization and chunk processing.
     *
     * Requirements: 1.7 - Chunked upload for files over 100MB
     */
    /**
     * Initialize chunked upload (public endpoint).
     */
    public function initChunkedUpload(Request $request): JsonResponse
    {
        try {
            // Apply privacy protection
            $this->privacyManager->sanitizeRequest($request);
            return $this->initializeChunkedUpload($request);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'INIT_ERROR',
                    'message' => 'Failed to initialize chunked upload',
                    'details' => ['error' => $e->getMessage()]
                ]
            ], 500);
        }
    }

    /**
     * Upload a chunk (public endpoint).
     */
    public function uploadChunkEndpoint(Request $request): JsonResponse
    {
        try {
            // Apply privacy protection
            $this->privacyManager->sanitizeRequest($request);
            return $this->uploadChunk($request);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'CHUNK_UPLOAD_ERROR',
                    'message' => 'Failed to upload chunk',
                    'details' => ['error' => $e->getMessage()]
                ]
            ], 500);
        }
    }

    /**
     * Finalize chunked upload by assembling chunks.
     *
     * Requirements: 1.7 - Complete chunked upload process
     */
    public function finalizeUpload(Request $request): JsonResponse
    {
        try {
            // Apply privacy protection
            $this->privacyManager->sanitizeRequest($request);

            $validator = Validator::make($request->all(), [
                'session_id' => 'required|string',
                'expiration_days' => 'nullable|integer|min:1|max:365',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'error' => [
                        'code' => 'VALIDATION_ERROR',
                        'message' => 'Invalid finalization request',
                        'details' => $validator->errors()->toArray()
                    ]
                ], 422);
            }

            $sessionId = $request->input('session_id');
            $expirationDays = $request->input('expiration_days');

            // Set appropriate timeout for large file processing
            set_time_limit(1800); // 30 minutes for very large files

            // Use conservative memory limit since we're streaming
            ini_set('memory_limit', '512M');

            // Finalize the chunked upload
            $fileModel = $this->chunkedUploadService->finalizeUpload($sessionId, $expirationDays);

            // Log privacy-compliant action
            $this->privacyManager->createPrivacyLog('chunked_upload_finalized', [
                'file_id' => $fileModel->file_id,
                'file_size' => $fileModel->file_size,
                'mime_type' => $fileModel->mime_type,
                'session_id' => $sessionId,
            ]);

            return response()->json([
                'success' => true,
                'data' => [
                    'file_id' => $fileModel->file_id,
                    'original_name' => $fileModel->original_name,
                    'file_size' => $fileModel->file_size,
                    'human_size' => $fileModel->getHumanFileSize(),
                    'mime_type' => $fileModel->mime_type,
                    'download_url' => $fileModel->getDownloadUrl(),
                    'preview_url' => $fileModel->getPreviewUrl(),
                    'info_url' => $fileModel->getInfoUrl(),
                    'expires_at' => $fileModel->expires_at?->toISOString(),
                    'created_at' => $fileModel->created_at->toISOString(),
                    'delete_token' => $fileModel->delete_token,
                ]
            ]);

        } catch (\Exception $e) {
            // Provide more specific error handling for timeout issues
            $errorCode = 'FINALIZATION_ERROR';
            $errorMessage = 'Failed to finalize upload';

            if (strpos($e->getMessage(), 'timeout') !== false ||
                strpos($e->getMessage(), 'time limit') !== false) {
                $errorCode = 'TIMEOUT_ERROR';
                $errorMessage = 'Upload finalization timed out. Please try uploading smaller chunks or contact support for very large files.';
            } elseif (strpos($e->getMessage(), 'memory') !== false) {
                $errorCode = 'MEMORY_ERROR';
                $errorMessage = 'Insufficient memory to process this file size. Please try uploading smaller files.';
            }

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => $errorCode,
                    'message' => $errorMessage,
                    'details' => ['error' => $e->getMessage()],
                    'retry_suggestion' => $errorCode === 'TIMEOUT_ERROR' ? 'Try uploading with smaller chunk sizes or contact support' : null
                ]
            ], $errorCode === 'TIMEOUT_ERROR' ? 524 : 500);
        }
    }

    /**
     * Display file information page.
     *
     * Requirements: 1.4 - Provide file information and download options
     */
    public function show(string $fileId): Response
    {
        // Apply privacy protection
        $this->privacyManager->preventLogging();

        $file = $this->fileService->retrieve($fileId);

        if (!$file) {
            abort(404, 'File not found or has expired');
        }

        return Inertia::render('File/Show', [
            'file' => [
                'file_id' => $file->file_id,
                'original_name' => $file->original_name,
                'file_size' => $file->file_size,
                'human_file_size' => $file->getHumanFileSize(),
                'mime_type' => $file->mime_type,
                'download_url' => $file->getDownloadUrl(),
                'preview_url' => $file->getPreviewUrl(),
                'info_url' => $file->getInfoUrl(),
                'expires_at' => $file->expires_at?->toISOString(),
                'is_expired' => $file->isExpired(),
                'created_at' => $file->created_at->toISOString(),
                'can_delete' => $file->canDelete(),
                'delete_token' => $file->delete_token,
            ]
        ]);
    }

    /**
     * Initialize chunked upload session.
     */
    private function initializeChunkedUpload(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'filename' => 'required|string|max:255',
            'size' => 'required|integer|min:1|max:' . $this->getMaxFileSize(),
            'chunk_size' => 'nullable|integer|min:1048576|max:10485760', // 1MB to 10MB
            'expiration_days' => 'nullable|integer|min:1|max:365',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Invalid initialization request',
                    'details' => $validator->errors()->toArray()
                ]
            ], 422);
        }

        $originalName = $request->input('filename'); // Changed from 'original_name' to match API spec
        $totalSize = $request->input('size'); // Changed from 'total_size' to match API spec
        $chunkSize = $request->input('chunk_size') ?? ChunkedUploadService::calculateOptimalChunkSize($totalSize);
        $expirationDays = $request->input('expiration_days'); // Store expiration for later use

        // Validate file size using validation service
        if ($totalSize > $this->fileValidationService->getMaxFileSize()) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'FILE_TOO_LARGE',
                    'message' => 'File size exceeds maximum limit',
                    'details' => [
                        'max_size' => $this->fileValidationService->getMaxFileSize(),
                        'file_size' => $totalSize
                    ]
                ]
            ], 413);
        }

        $session = $this->chunkedUploadService->initializeSession($originalName, $totalSize, $chunkSize, $expirationDays);

        return response()->json([
            'success' => true,
            'data' => [
                'session_id' => $session->session_id,
                'chunk_size' => $session->chunk_size,
                'total_chunks' => ceil($session->total_size / $session->chunk_size),
                'expires_at' => $session->expires_at->toISOString(),
            ]
        ]);
    }

    /**
     * Upload a single chunk.
     */
    private function uploadChunk(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'session_id' => 'required|string',
            'chunk_index' => 'required|integer|min:0',
            'chunk' => 'required|file',
        ], [
            'session_id.required' => 'The session id field is required.',
            'chunk_index.required' => 'The chunk index field is required.',
            'chunk.required' => 'The chunk field is required.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Invalid chunk upload request',
                    'details' => $validator->errors()->toArray()
                ]
            ], 422);
        }

        $sessionId = $request->input('session_id');
        $chunkIndex = $request->input('chunk_index');
        $chunkFile = $request->file('chunk');

        // Validate chunk (basic validation for chunks)
        $chunkValidation = $this->fileValidationService->validateChunk($chunkFile, $chunkFile->getSize());
        if (!$chunkValidation['valid']) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'CHUNK_VALIDATION_FAILED',
                    'message' => 'Chunk validation failed',
                    'details' => $chunkValidation['error']
                ]
            ], 422);
        }

        $result = $this->chunkedUploadService->uploadChunk($sessionId, $chunkIndex, $chunkFile);

        // Format response to match API specification
        return response()->json([
            'success' => true,
            'data' => [
                'session_id' => $sessionId,
                'chunk_index' => $chunkIndex,
                'uploaded_chunks' => $result['uploaded_chunks'],
                'total_chunks' => $result['total_chunks'],
                'progress' => round($result['progress'], 1),
                'next_chunk_index' => $result['next_chunk'],
            ]
        ]);
    }

    /**
     * Resume interrupted chunked upload.
     */
    private function resumeChunkedUpload(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'session_id' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'VALIDATION_ERROR',
                    'message' => 'Invalid resume request',
                    'details' => $validator->errors()->toArray()
                ]
            ], 422);
        }

        try {
            $sessionId = $request->input('session_id');
            $sessionInfo = $this->chunkedUploadService->resumeUpload($sessionId);

            // Log privacy-compliant action
            $this->privacyManager->createPrivacyLog('chunked_upload_resumed', [
                'session_id' => $sessionId,
                'progress' => $sessionInfo['progress'],
                'missing_chunks' => count($sessionInfo['missing_chunks']),
            ]);

            return response()->json([
                'success' => true,
                'data' => $sessionInfo
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'RESUME_ERROR',
                    'message' => 'Failed to resume upload',
                    'details' => ['error' => $e->getMessage()]
                ]
            ], 500);
        }
    }

    /**
     * Validate upload request.
     */
    private function validateUploadRequest(Request $request): \Illuminate\Validation\Validator
    {
        return Validator::make($request->all(), [
            'file' => [
                'required',
                'file',
                // Remove max validation - we'll handle size validation in FileValidationService
            ],
            'expiration_days' => 'nullable|integer|min:1|max:365',
        ]);
    }

    /**
     * Get maximum file size in bytes.
     */
    private function getMaxFileSize(): int
    {
        return $this->fileValidationService->getMaxFileSize();
    }

    /**
     * Get supported file formats information.
     */
    private function getSupportedFormats(): array
    {
        return [
            'images' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'],
            'videos' => ['mp4', 'webm', 'ogg', 'avi', 'mov'],
            'audio' => ['mp3', 'wav', 'ogg', 'aac', 'flac'],
            'documents' => ['pdf', 'txt', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'],
            'archives' => ['zip', 'rar', '7z', 'tar', 'gz'],
            'code' => ['js', 'css', 'html', 'php', 'py', 'java', 'cpp', 'c', 'json', 'xml'],
        ];
    }

    /**
     * Get storage and duplicate statistics.
     *
     * Requirements: 5.6 - Storage optimization for identical files
     */
    public function stats(): JsonResponse
    {
        try {
            // Apply privacy protection
            $this->privacyManager->preventLogging();

            $storageStats = $this->fileService->getStorageStats();
            $duplicateStats = $this->fileService->getDuplicateStats();

            return response()->json([
                'success' => true,
                'data' => [
                    'storage' => $storageStats,
                    'duplicates' => $duplicateStats,
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'STATS_ERROR',
                    'message' => 'Failed to retrieve statistics',
                    'details' => ['error' => $e->getMessage()]
                ]
            ], 500);
        }
    }

    /**
     * Find duplicate files for a given file ID.
     *
     * Requirements: 5.6 - Duplicate detection
     */
    public function duplicates(string $fileId): JsonResponse
    {
        try {
            // Apply privacy protection
            $this->privacyManager->preventLogging();

            $duplicates = $this->fileService->findDuplicates($fileId);

            return response()->json([
                'success' => true,
                'data' => [
                    'file_id' => $fileId,
                    'duplicates' => $duplicates,
                    'count' => count($duplicates),
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'DUPLICATES_ERROR',
                    'message' => 'Failed to find duplicates',
                    'details' => ['error' => $e->getMessage()]
                ]
            ], 500);
        }
    }

    /**
     * Display API documentation page.
     */
    public function apiDocs(): Response
    {
        // Apply privacy protection
        $this->privacyManager->preventLogging();

        return Inertia::render('Docs/Api', [
            'maxFileSize' => $this->getMaxFileSize(),
            'chunkThreshold' => 26214400, // 25MB threshold for chunked uploads
        ]);
    }

    /**
     * Check if file type is previewable.
     */
    private function isPreviewable(string $mimeType): bool
    {
        $previewableMimes = [
            'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml',
            'video/mp4', 'video/webm', 'video/ogg',
            'audio/mpeg', 'audio/wav', 'audio/ogg', 'audio/aac',
            'text/plain', 'text/html', 'text/css', 'text/javascript',
            'application/json', 'application/xml', 'application/pdf',
        ];

        return in_array($mimeType, $previewableMimes);
    }

    /**
     * Get upload configuration for frontend.
     */
    public function getUploadConfig(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'chunk_size' => (int) config('filehosting.chunk_size', 2097152),
                'max_file_size' => (int) $this->getMaxFileSize(),
                'chunk_threshold' => 26214400, // 25MB threshold for chunked uploads
                'session_timeout_hours' => (int) config('filehosting.chunked_upload_session_timeout_hours', 48),
                'max_retries' => (int) config('filehosting.chunked_upload_max_retries', 3),
            ]
        ]);
    }

    /**
     * Get detailed information about an upload session.
     */
    public function getSessionDetails(string $sessionId): JsonResponse
    {
        try {
            $details = $this->chunkedUploadService->getSessionDetails($sessionId);

            return response()->json([
                'success' => true,
                'data' => $details
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'SESSION_NOT_FOUND',
                    'message' => $e->getMessage()
                ]
            ], 404);
        }
    }

    /**
     * Get real-time upload metrics and server performance data.
     */
    public function getUploadMetrics(): JsonResponse
    {
        try {
            $metrics = $this->chunkedUploadService->getUploadMetrics();

            return response()->json([
                'success' => true,
                'data' => $metrics
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'METRICS_ERROR',
                    'message' => 'Failed to retrieve upload metrics'
                ]
            ], 500);
        }
    }
}
