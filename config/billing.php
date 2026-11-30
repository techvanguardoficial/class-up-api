<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cobranca em atraso
    |--------------------------------------------------------------------------
    |
    | Configura o aviso automatico de mensalidade vencida, enviado por
    | WhatsApp (WAHA) para os responsaveis do aluno.
    |
    */

    'reminders' => [

        // Liga o envio automatico agendado.
        'enabled' => env('BILLING_REMINDERS_ENABLED', true),

        // Marca como "late" os pagamentos pendentes cuja data de vencimento
        // ja passou, antes de selecionar quem avisar.
        'mark_late' => env('BILLING_MARK_LATE', true),

        // Dias de atraso em que o aviso e disparado. Null (ou vazio) avisa
        // todo pagamento em atraso que ainda esteja na janela de reenvio.
        'days_overdue' => env('BILLING_REMINDER_DAYS', '1,5,15'),

        // Nao reenvia aviso do mesmo pagamento antes deste intervalo.
        'resend_after_days' => env('BILLING_REMINDER_RESEND_DAYS', 3),

        // Teto de avisos por execucao, para nao estourar a WAHA.
        'max_per_run' => env('BILLING_REMINDER_MAX_PER_RUN', 200),

        // Horario do agendamento diario.
        'daily_at' => env('BILLING_REMINDER_TIME', '09:00'),

        // Quando nenhum responsavel do aluno tem telefone, avisa o
        // telefone da escola para que alguem faca a cobranca manualmente.
        'fallback_to_school' => env('BILLING_REMINDER_FALLBACK_SCHOOL', true),

        /*
        | Mensagem enviada. Placeholders disponiveis:
        |   :guardian  nome do responsavel
        |   :student   nome do aluno
        |   :school    nome da escola
        |   :amount    valor formatado (ex.: 250,00)
        |   :due_date  vencimento (dd/mm/aaaa)
        |   :days      dias de atraso
        */
        'message' => env('BILLING_REMINDER_MESSAGE', 'Ola :guardian! Identificamos que a mensalidade de :student, no valor de R$ :amount, venceu em :due_date e esta :days dia(s) em atraso. Se o pagamento ja foi feito, desconsidere esta mensagem. Qualquer duvida, estamos a disposicao. :school'),

        /*
        | Aviso interno mandado ao telefone da escola no fallback. Aceita os
        | mesmos placeholders da mensagem principal.
        */
        'school_fallback_message' => env('BILLING_REMINDER_SCHOOL_MESSAGE', 'Aviso interno :school: a mensalidade de :student, no valor de R$ :amount, venceu em :due_date e esta :days dia(s) em atraso. Nao foi possivel avisar o responsavel por falta de telefone cadastrado.'),
    ],

];
