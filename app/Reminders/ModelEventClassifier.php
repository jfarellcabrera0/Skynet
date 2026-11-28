<?php

namespace App\Reminders;

use App\Services\Brain\ChatModel;

/**
 * Refines the keyword rules with the local brain: only events the rules call
 * routine are sent to the model, with one short prompt each. Any failure or
 * unclear answer falls back to the rules, so reminders never depend on the
 * model being up. Everything stays on the local model stack.
 */
class ModelEventClassifier implements EventClassifier
{
    public function __construct(
        private readonly RuleBasedEventClassifier $rules,
        private readonly ChatModel $model,
    ) {}

    public function classify(array $event): Classification
    {
        $byRules = $this->rules->classify($event);

        if ($byRules->category !== EventCategory::Routine) {
            return $byRules;
        }

        $categories = implode(', ', array_map(fn (EventCategory $c): string => $c->value, EventCategory::cases()));

        $description = 'Título: '.mb_substr((string) ($event['title'] ?? ''), 0, 200);

        if (is_string($event['location'] ?? null) && $event['location'] !== '') {
            $description .= "\nLugar: ".mb_substr($event['location'], 0, 200);
        }

        try {
            $reply = $this->model->chat([
                [
                    'role' => 'system',
                    'content' => "Clasifica eventos de calendario. Responde solo con una de estas palabras: {$categories}. "
                        .'celebracion = boda o gran celebración; viaje = viaje o vuelo; importante = examen, entrevista o reunión decisiva; '
                        .'medico = cita médica; cumpleanos = cumpleaños; rutina = todo lo demás.',
                ],
                ['role' => 'user', 'content' => $description],
            ]);
        } catch (\Throwable) {
            return $byRules;
        }

        $answer = RuleBasedEventClassifier::fold($reply['content']);

        foreach (EventCategory::cases() as $category) {
            if (str_contains($answer, $category->value)) {
                return new Classification($category, 'model');
            }
        }

        return $byRules;
    }
}
