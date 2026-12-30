<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateReportDefinitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'sometimes|required|string|max:255',
            'category' => 'sometimes|required|string|max:100',
            'page_setup' => 'nullable|array',
            'layout_json' => 'nullable|array',
            'parameters_json' => 'nullable|array',
            'queries_json' => 'nullable|array',
        ];
    }
}
