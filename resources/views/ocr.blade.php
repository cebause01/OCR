<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Professional OCR ID/Passport Extractor</title>
    @vite('resources/css/app.css')
</head>
<body class="bg-gray-900 text-gray-100 min-h-screen flex flex-col">
    <header class="bg-gray-800 py-6 shadow-lg">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h1 class="text-3xl font-bold text-white">OCR Identification Extractor</h1>
            <p class="mt-2 text-gray-300">Upload your ID or passport for instant information extraction</p>
        </div>
    </header>

    <main class="flex-grow container mx-auto px-4 py-8">
        <div class="max-w-4xl mx-auto">
            <div class="bg-gray-800 rounded-lg shadow-xl p-6 mb-8">
                <h2 class="text-2xl font-semibold mb-4 text-white">Upload Document</h2>
                <form action="/ocr" method="POST" enctype="multipart/form-data" class="space-y-4">
                    @csrf
                    <div>
                        <label for="image" class="block text-sm font-medium text-gray-300 mb-2">Select Image</label>
                        <input type="file" name="image" id="image" accept="image/*" required class="block w-full text-sm text-gray-300 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-semibold file:bg-blue-600 file:text-white hover:file:bg-blue-700 cursor-pointer">
                    </div>
                    <button type="submit" class="w-full bg-blue-600 text-white py-3 px-4 rounded-md font-semibold hover:bg-blue-700 transition duration-300">Upload and Extract</button>
                </form>
            </div>

            @if($info)
                <div class="bg-gray-800 rounded-lg shadow-xl p-6">
                    <div class="flex items-center justify-between mb-4">
                        <h2 class="text-2xl font-semibold text-white">Extracted Information</h2>
                        @if(!empty($docType))
                            <span class="inline-flex items-center rounded-full bg-blue-600 px-3 py-1 text-xs font-semibold uppercase tracking-wide">{{ $docType }}</span>
                        @elseif(!empty($info['doc_type']))
                            <span class="inline-flex items-center rounded-full bg-blue-600 px-3 py-1 text-xs font-semibold uppercase tracking-wide">{{ $info['doc_type'] }}</span>
                        @endif
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6">
                        <div class="bg-gray-700 p-4 rounded-md">
                            <h3 class="text-lg font-medium text-blue-300 mb-2">Full Name</h3>
                            <p class="text-gray-100">{{ $info['full_name'] }}</p>
                        </div>
                        <div class="bg-gray-700 p-4 rounded-md">
                            <h3 class="text-lg font-medium text-blue-300 mb-2">Date of Birth</h3>
                            <p class="text-gray-100">{{ $info['dob'] }}</p>
                        </div>
                        @if(($docType ?? $info['doc_type'] ?? '') === 'passport')
                            <div class="bg-gray-700 p-4 rounded-md">
                                <h3 class="text-lg font-medium text-blue-300 mb-2">Passport Number</h3>
                                <p class="text-gray-100">{{ $info['passport_number'] ?? 'Not found' }}</p>
                            </div>
                        @else
                            <div class="bg-gray-700 p-4 rounded-md">
                                <h3 class="text-lg font-medium text-blue-300 mb-2">IC Number</h3>
                                <p class="text-gray-100">{{ $info['ic_number'] ?? 'Not found' }}</p>
                            </div>
                        @endif
                        <div class="bg-gray-700 p-4 rounded-md md:col-span-2">
                            <h3 class="text-lg font-medium text-blue-300 mb-2">Address</h3>
                            <p class="text-gray-100 whitespace-pre-line">{{ $info['address'] }}</p>
                        </div>
                    </div>
                    <div class="bg-gray-700 p-4 rounded-md">
                        <h3 class="text-lg font-medium text-blue-300 mb-2">Raw OCR Text</h3>
                        <pre class="text-gray-300 text-sm overflow-x-auto">{{ $raw_text }}</pre>
                    </div>
                </div>
            @endif
        </div>
    </main>

    <footer class="bg-gray-800 py-4 mt-auto">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 text-center text-gray-400">
            &copy; {{ date('Y') }} OCR Extractor. All rights reserved.
        </div>
    </footer>
</body>
</html>
