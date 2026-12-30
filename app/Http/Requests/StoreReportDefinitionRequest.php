<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreReportDefinitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'category' => 'required|string|max:100',
            'page_setup' => 'nullable|array',
            'layout_json' => 'nullable|array',
            'parameters_json' => 'nullable|array',
            'queries_json' => 'nullable|array',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'El nombre del reporte es obligatorio',
            'category.required' => 'La categoría es obligatoria',
        ];
    }
}
