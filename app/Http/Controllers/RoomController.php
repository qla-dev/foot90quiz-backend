<?php

namespace App\Http\Controllers;

use App\Models\Question;
use App\Models\QuizMatch;
use App\Models\Room;
use App\Models\User;
use App\Services\Foot90Pro;
use App\Services\RoomRealtime;
use App\Services\StreakProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RoomController extends Controller
{
    public function create(Request $request, Foot90Pro $pro): array
    {
        $input = $request->validate([
            'id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:18'],
            'pack' => ['required', Rule::in(Question::PACKS)],
            'seconds' => ['required', 'integer', Rule::in(QuizMatch::ANSWER_TIMES)],
        ]);

        if ($input['pack'] !== 'europe') {
            $host = $request->user();
            $existing = Room::where('host_id', $host->id)->find($input['id']);
            if ($existing) {
                return $existing->snapshot($host->id);
            }
            $pro->authorizePack($host, $input['pack']);
        }

        return DB::transaction(function () use ($request, $input) {
            $host = User::lockForUpdate()->findOrFail($request->user()->id);
            $existing = Room::where('host_id', $host->id)->find($input['id']);
            if ($existing) {
                return $existing->snapshot($host->id);
            }
            $questions = Question::where('pack', $input['pack'])->where('has_clues', false)
                ->inRandomOrder()->limit(10)->get()->pluck('content')->all();
            abort_if(count($questions) < 10, 503, 'There are too few questions in this pack.');

            do {
                $code = Str::upper(Str::random(6));
            } while (Room::where('code', $code)->exists());

            return Room::create([
                'id' => $input['id'],
                'pack' => $input['pack'],
                'seconds' => $input['seconds'],
                'code' => $code,
                'host_id' => $host->id,
                'phase' => 'lobby',
                'position' => 0,
                'players' => [$host->id => ['name' => $input['name'], 'score' => 0]],
                'questions' => $questions,
                'answers' => [],
            ])->snapshot($host->id);
        }, 3);
    }

    public function show(Request $request, string $code): array
    {
        $room = $this->findRoom($code);
        $playerId = $request->user()->id;
        abort_unless(isset($room->players[$playerId]), 403);

        return $room->snapshot($playerId);
    }

    public function authorizeRealtime(Request $request, string $code): JsonResponse
    {
        $input = $request->validate([
            'socket_id' => ['required', 'string', 'max:60', 'regex:/\A\d+\.\d+\z/'],
            'channel_name' => ['required', 'string', 'max:80'],
        ]);
        $room = $this->findRoom($code);
        abort_unless(isset($room->players[$request->user()->id]), 403);
        $realtime = RoomRealtime::forRoom($room);
        abort_unless($realtime, 503, 'Realtime is unavailable.');
        abort_unless($realtime['channel'] === $input['channel_name'], 403);

        $signature = Broadcast::connection('pusher')->getPusher()
            ->authorizeChannel($realtime['channel'], $input['socket_id']);

        return response()->json(json_decode($signature, true))->header('Cache-Control', 'no-store');
    }

    public function advance(Request $request, string $code, string $action, StreakProgress $streak, RoomRealtime $realtime): array
    {
        $rule = match ($action) {
            'join' => ['name' => ['required', 'string', 'max:18']],
            'answer' => ['position' => ['required', 'integer', 'min:0'], 'choice' => ['required', 'integer', 'between:0,3']],
            'next' => ['position' => ['required', 'integer', 'min:0']],
            default => [],
        };
        $input = $request->validate($rule);

        return DB::transaction(function () use ($request, $code, $action, $input, $streak, $realtime) {
            $room = $this->findRoom($code, lock: true);
            $playerId = $request->user()->id;
            $players = $room->players;
            $phaseBefore = $room->phaseNow();
            if ($action === 'join') {
                if (! isset($players[$playerId])) {
                    abort_unless($room->phase === 'lobby', 409, 'This match has already started.');
                    abort_if(count($players) >= 12, 409, 'This room is full.');
                    $players[$playerId] = ['name' => $input['name'], 'score' => 0];
                }
            } else {
                if ($action === 'leave' && ! isset($players[$playerId])) {
                    return ['phase' => 'closed'];
                }
                abort_unless(isset($players[$playerId]), 403);
                $host = $room->host_id === $playerId;

                switch ($action) {
                    case 'leave':
                        if ($host && $room->phase !== 'finished') {
                            $room->phase = 'closed';
                        }
                        unset($players[$playerId]);
                        break;
                    case 'start':
                        abort_unless($host, 403);
                        if ($room->phase === 'lobby') {
                            abort_if(count($players) < 2, 409, 'Invite at least one player to start.');
                            $room->phase = 'playing';
                            $room->deadline = now()->addSeconds($room->seconds);
                        }
                        break;
                    case 'answer':
                        if ($room->phaseNow() === 'playing' && $room->position === (int) $input['position'] &&
                            ! isset($room->answers[$playerId])) {
                            $choice = (int) $input['choice'];
                            $room->answers = $room->answers + [$playerId => $choice];
                            if ($choice === $room->questions[$room->position]['answer']) {
                                $players[$playerId]['score']++;
                                $streak->recordLiveCorrect($room->id, $room->position, $playerId, $room->deadline);
                            }
                        }
                        break;
                    case 'next':
                        abort_unless($host, 403);
                        if ($room->phaseNow() === 'review' && $room->position === (int) $input['position']) {
                            if ($room->position + 1 === count($room->questions)) {
                                $room->phase = 'finished';
                            } else {
                                $room->position++;
                                $room->answers = [];
                                $room->deadline = now()->addSeconds($room->seconds);
                            }
                        }
                        break;
                }
            }

            $room->players = $players;
            if (in_array($action, ['answer', 'leave'], true) && in_array($room->phaseNow(), ['review', 'closed'], true)) {
                $streak->revealLiveCorrect($room->id, $room->position);
            }
            if ($room->isDirty()) {
                $room->save();
                if ($action !== 'answer' || $phaseBefore !== $room->phaseNow()) {
                    DB::afterCommit(fn () => $realtime->publish($room));
                }
            }

            return $action === 'leave' ? ['phase' => 'closed'] : $room->snapshot($playerId);
        }, 3);
    }

    private function findRoom(string $code, bool $lock = false): Room
    {
        $query = Room::where('code', Str::upper($code))->where('created_at', '>', now()->subHours(6));
        $room = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if($room === null, 404, 'This room was not found or has expired.');
        abort_if($room->phase === 'closed', 410, 'The host closed this room.');

        return $room;
    }
}
