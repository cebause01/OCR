<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\OcrController;
use Illuminate\Http\Request;

Route::get('/', [OcrController::class, 'index']);
Route::get('/ocr', function () { return redirect('/'); });
Route::post('/ocr', [OcrController::class, 'process']);

Route::get('/test-upload', function () {
    return view('test-upload');
});

Route::post('/test-upload', function (Request $request) {
    \Log::info('Test upload request', [
        'has_file' => $request->hasFile('image'),
        'all_files' => $request->allFiles(),
        'request_data' => $request->all(),
        'content_type' => $request->header('Content-Type'),
        'content_length' => $request->header('Content-Length'),
        'php_upload_max_filesize' => ini_get('upload_max_filesize'),
        'php_post_max_size' => ini_get('post_max_size'),
        'php_max_file_uploads' => ini_get('max_file_uploads'),
        'raw_input' => substr(file_get_contents('php://input'), 0, 200)
    ]);
    
    if ($request->hasFile('image')) {
        $file = $request->file('image');
        \Log::info('File details', [
            'original_name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
            'is_valid' => $file->isValid(),
            'error' => $file->getError(),
            'error_message' => $file->getErrorMessage()
        ]);
        return response()->json(['success' => true, 'file_info' => [
            'name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'mime' => $file->getMimeType()
        ]]);
    }
    
    return response()->json(['success' => false, 'message' => 'No file uploaded', 'debug' => [
        'has_file' => $request->hasFile('image'),
        'all_files_count' => count($request->allFiles()),
        'php_limits' => [
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size'),
            'max_file_uploads' => ini_get('max_file_uploads')
        ]
    ]]);
});
