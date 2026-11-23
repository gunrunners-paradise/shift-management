<?php

namespace App\Http\Requests;

class ManagerCalendarWeekRequest extends CalendarWeekRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_active && $this->user()->isManager();
    }

    public function rules(): array
    {
        return parent::rules() + ['day' => ['nullable', 'date_format:Y-m-d']];
    }
}
