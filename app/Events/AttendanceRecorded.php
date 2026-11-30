<?php

namespace App\Events;

use App\Models\Attendance;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Presenca registrada: alimenta o painel ao vivo da escola.
 */
class AttendanceRecorded implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(public readonly Attendance $attendance)
    {
    }

    /**
     * Canal privado da escola dona do registro.
     *
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('school.' . $this->attendance->school_id)];
    }

    public function broadcastAs(): string
    {
        return 'attendance.recorded';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $attendance = $this->attendance->loadMissing('student:id,name', 'classSession:id,name');

        return [
            'attendance_id' => $attendance->id,
            'student_id' => $attendance->student_id,
            'student_name' => $attendance->student?->name,
            'class_session_id' => $attendance->class_session_id,
            'class_session_name' => $attendance->classSession?->name,
            'status' => $attendance->status,
            'date' => $attendance->date?->toDateString() ?? (string) $attendance->date,
            'recorded_at' => now()->toIso8601String(),
        ];
    }
}
