# OCR Web App

Laravel-based web application for uploading images and extracting text via OCR.

## Features

- Image upload and OCR processing
- Web UI for document text extraction
- Built on Laravel with Tailwind CSS

## Requirements

- PHP 8.2+
- Composer
- Node.js & npm

## Setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan serve
```

## Usage

1. Open the app in your browser
2. Upload an image
3. View extracted text from the OCR pipeline

## Routes

- `GET /` — Upload UI
- `POST /ocr` — Process uploaded image
