<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExamCorrectionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'exam_session_id' => $this->exam_session_id,
            'exam_question_id' => $this->exam_question_id,
            'question_number' => $this->question_number,
            'exam_question_number' => $this->examQuestion->question_number,
            'question_type' => $this->examQuestion->question_type,
            'question_content' => $this->examQuestion->content,
            'student_answer' => $this->student_answer,
            'key_answer' => $this->examQuestion->key_answer,
            'score_earned' => $this->score_earned,
            'max_score' => $this->examQuestion->score_value,
            'is_correct' => $this->is_correct, // null, true, or false
            'correction_notes' => $this->correction_notes,
            'answered_at' => $this->answered_at,
            'metadata' => $this->metadata,
            'integrity' => $this->metadata['anti_cheating'] ?? null,
            'options' => $this->examQuestion->options, // Context for MC/Multiple Answer
            'tags' => $this->examQuestion->originalQuestion ? $this->examQuestion->originalQuestion->tags->pluck('name') : [],
            'exam_reading_material' => new \App\Http\Resources\ExamReadingMaterialResource($this->examQuestion->examReadingMaterial),
            'session' => $this->whenLoaded('examSession', function () {
                return [
                    'id' => $this->examSession->id,
                    'is_corrected' => $this->examSession->is_corrected,
                    'student' => [
                        'id' => $this->examSession->user->id,
                        'name' => $this->examSession->user->name,
                        'email' => $this->examSession->user->email,
                    ],
                ];
            }),
        ];
    }
}
