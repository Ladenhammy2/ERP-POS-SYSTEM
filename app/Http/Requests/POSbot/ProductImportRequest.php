<?php

namespace App\Http\Requests\POSbot;

use Illuminate\Foundation\Http\FormRequest;

class ProductImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:10240'],
            'skip_errors' => ['nullable', 'boolean'],
            'has_header' => ['nullable', 'boolean'],
            'dry_run' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Please upload a file to import.',
            'file.mimes' => 'Only .xlsx, .xls, and .csv files are supported.',
            'file.max' => 'The file may not be larger than 10MB.',
        ];
    }

    public function skipErrors(): bool
    {
        return $this->boolean('skip_errors');
    }

    public function shouldUseHeader(): bool
    {
        // Default to true when not explicitly provided.
        return $this->has('has_header') ? $this->boolean('has_header') : true;
    }

    public function dryRun(): bool
    {
        return $this->boolean('dry_run');
    }
}
