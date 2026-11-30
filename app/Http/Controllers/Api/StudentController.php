<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\Grade;
use App\Models\Guardian;
use App\Traits\PaginatesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class StudentController extends Controller
{
    use PaginatesRequests;

    /**
     * Admin da própria escola, ou responsável/aluno vinculado ao registro.
     */
    private function canManageStudent($user, Student $student): bool
    {
        if ($user->role === 'admin') {
            return $user->school_id !== null && $user->school_id === $student->school_id;
        }

        return $student->user_id === $user->id
            || $student->guardians()->where('user_id', $user->id)->exists();
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $role = $user->role;

        if ($role === 'admin') {
            if (!$user->school_id) {
                return response()->json(['message' => 'Usuário não está vinculado a nenhuma escola.'], 403);
            }

            $query = Student::where('school_id', $user->school_id);
        } else {
            $query = Student::where('user_id', $user->id);
        }

        // Filter by user_id if provided (only admins can filter by other users)
        if ($request->has('user_id')) {
            if ($role !== 'admin' && $request->user_id != $user->id) {
                return response()->json(['message' => 'Acesso negado.'], 403);
            }
            $query->where('user_id', $request->user_id);
        }

        $students = $query->with('guardians')->paginate($request->per_page ?? 15);
        return response()->json($students);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'modality' => 'required|string|max:255',
            'outside_school_name' => 'nullable|string|max:255',
            'level' => 'required|string|max:255',
            'birth_date' => 'nullable|date',
            'photo_url' => 'nullable|url|max:2048',
            'next_class' => 'nullable|string|max:255',
            'guardian_relationship' => 'nullable|string|max:255',
        ]);

        $user = $request->user();

        // Ensure user belongs to a school
        if (!$user->school_id) {
            return response()->json(['message' => 'Usuário não está vinculado a nenhuma escola.'], 403);
        }

        return DB::transaction(function () use ($request, $user, $validated) {
            // 1. Create Student
            // photo_url e next_class vinham do formulario e eram
            // descartados aqui: o campo era preenchido e nao salvava.
            $student = Student::create([
                'name' => $validated['name'],
                'modality' => $validated['modality'],
                'outside_school_name' => $validated['outside_school_name'] ?? null,
                'level' => $validated['level'],
                'birth_date' => $validated['birth_date'] ?? null,
                'photo_url' => $validated['photo_url'] ?? null,
                'next_class' => $validated['next_class'] ?? null,
                'user_id' => $user->id,
                'school_id' => $user->school_id,
                'status' => 'active',
            ]);

            // 2. Create or get Guardian for the authenticated user
            $guardian = Guardian::firstOrCreate(
                [
                    'user_id' => $user->id,
                    'school_id' => $user->school_id,
                ],
                [
                    'name' => $user->name . ' ' . $user->last_name,
                    'phone' => $user->phone ?? null,
                ]
            );

            // 3. Link Guardian to Student
            $guardian->students()->attach($student->id, [
                'relationship' => $request->guardian_relationship ?? 'responsável',
            ]);

            return response()->json([
                'message' => 'Aluno cadastrado com sucesso.',
                'student' => $student->load('guardians'),
            ], Response::HTTP_CREATED);
        });
    }

    /**
     * Ficha do aluno.
     *
     * Carrega apenas o que e limitado por natureza (responsaveis e plano de
     * pagamento). Historico de matriculas, pagamentos, frequencia e notas
     * cresce sem teto e saiu para sub-recursos paginados.
     */
    public function show(Request $request, Student $student)
    {
        if (! $this->canManageStudent($request->user(), $student)) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        return response()->json($student->load(
            'user',
            'guardians',
            'studentPaymentPlans.schoolPaymentPlan'
        ));
    }

    /**
     * Matriculas do aluno.
     */
    public function enrollments(Request $request, Student $student)
    {
        if (! $this->canManageStudent($request->user(), $student)) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        return response()->json(
            $student->enrollments()
                ->with('classroom')
                ->orderByDesc('year')
                ->paginate($this->perPage($request))
        );
    }

    /**
     * Pagamentos do aluno.
     */
    public function payments(Request $request, Student $student)
    {
        if (! $this->canManageStudent($request->user(), $student)) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        $query = $student->payments()->with(['schoolPaymentPlan', 'paymentMethod']);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        return response()->json(
            $query->orderByDesc('due_date')->paginate($this->perPage($request))
        );
    }

    /**
     * Frequencia do aluno.
     */
    public function attendances(Request $request, Student $student)
    {
        if (! $this->canManageStudent($request->user(), $student)) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        return response()->json(
            $student->attendances()
                ->with('classSession')
                ->orderByDesc('date')
                ->paginate($this->perPage($request))
        );
    }

    /**
     * Notas do aluno, por matricula.
     */
    public function grades(Request $request, Student $student)
    {
        if (! $this->canManageStudent($request->user(), $student)) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        return response()->json(
            Grade::whereIn('enrollment_id', $student->enrollments()->select('id'))
                ->with(['subject', 'enrollment:id,classroom_id,year'])
                ->paginate($this->perPage($request))
        );
    }

    public function update(Request $request, Student $student)
    {
        if (! $this->canManageStudent($request->user(), $student)) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        // Fora daqui: 'email', que validava unicidade numa coluna que
        // students nao tem (erro de SQL assim que o front mandasse o
        // campo), e guardian_name/guardian_email/guardian_phone, que
        // passavam pela validacao e eram descartados em silencio porque
        // nao sao colunas do aluno. Dados do responsavel se alteram em
        // PUT guardians/{guardian}/phone e no cadastro do responsavel.
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'modality' => 'sometimes|string|max:255',
            'outside_school_name' => 'nullable|string|max:255',
            'level' => 'sometimes|string|max:255',
            'status' => 'sometimes|in:active,inactive,suspended',
            'birth_date' => 'nullable|date',
            'photo_url' => 'nullable|url|max:2048',
            'next_class' => 'nullable|string|max:255',
            'health_info' => 'nullable|array',

            // Recusados em vez de descartados: a tela que mandava estes
            // campos prometia salvar o responsavel e nao salvava nada.
            'guardian_name' => 'prohibited',
            'guardian_email' => 'prohibited',
            'guardian_phone' => 'prohibited',
        ], [
            'guardian_name.prohibited' => 'Os dados do responsavel sao alterados no cadastro do responsavel.',
            'guardian_email.prohibited' => 'Os dados do responsavel sao alterados no cadastro do responsavel.',
            'guardian_phone.prohibited' => 'Os dados do responsavel sao alterados no cadastro do responsavel.',
        ]);

        $student->update($validated);
        return response()->json($student);
    }

    public function destroy(Request $request, Student $student)
    {
        if (! $this->canManageStudent($request->user(), $student)) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        $student->delete();
        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
