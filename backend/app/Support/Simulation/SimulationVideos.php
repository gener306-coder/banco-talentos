<?php

namespace App\Support\Simulation;

use App\Enums\VideoStatus;
use App\Jobs\ProcessInstitutionVideo;
use App\Models\InstitutionVideo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Videos promocionales ficticios para la demostración: tarjetas de texto dibujadas con ffmpeg, sin personas ni
 * material con derechos, que pasan por el mismo procesamiento que una subida real (HU-S9-01).
 */
final class SimulationVideos
{
    private const FONT = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';

    /** [título, frase en pantalla, descripción, color]; dos por institución, en orden. */
    private const CLIPS = [
        ['Del aula al almacén', 'Control de inventarios en una empresa real', 'Un alumno de Logística aplica la rotación de inventarios en un centro de distribución.', '0x991B30'],
        ['Operación aduanera en el puerto', 'Comercio exterior desde el primer día', 'Experiencia de Educación Dual en una agencia aduanal.', '0x57565B'],
        ['Mejora continua en planta', 'Calidad y manufactura esbelta', 'Estudiantes de Mecatrónica reducen desperdicios en la línea de ensamble.', '0x7A1626'],
        ['Programación de PLC', 'Automatización con mentores de la industria', 'Prácticas de automatización en una celda de manufactura.', '0x57565B'],
        ['Sensores para el campo', 'Tecnología para la agroindustria', 'Monitoreo de riego desarrollado por alumnos de Agronomía.', '0x991B30'],
        ['Mi primer proyecto de software', 'De la clase al equipo de desarrollo', 'Una aplicación web construida con una empresa de tecnología.', '0x57565B'],
    ];

    /** Devuelve cuántos videos quedaron listos en las primeras instituciones activas. */
    public static function create(int $institutions): int
    {
        $rows = DB::table('institutions')->where('is_active', true)->whereNotNull('name')->orderBy('id')
            ->limit(min($institutions, intdiv(count(self::CLIPS), 2)))->get(['id', 'name']);
        $ready = 0;
        foreach ($rows as $index => $institution) {
            $author = DB::table('users')->where('institution_id', $institution->id)->orderBy('id')->value('id');
            foreach (array_slice(self::CLIPS, $index * 2, 2) as $offset => $clip) {
                $ready += self::video($institution, $author, $clip, 20 - $index * 4 - $offset) ? 1 : 0;
            }
        }

        return $ready;
    }

    private static function video(object $institution, int $author, array $clip, int $daysAgo): bool
    {
        [$title, $phrase, $description, $color] = $clip;
        $work = sys_get_temp_dir().'/simulation-video-'.Str::uuid();
        File::ensureDirectoryExists($work);
        try {
            $layers = [];
            foreach ([['HISTORIAS DEL DUAL', 28, '0x57565B', 160], [$institution->name, 42, $color, 225], [$phrase, 34, '0x2B2A2E', 310],
                [$title, 28, 'white', 479], ['Video de demostración · contenido ficticio', 22, '0x57565B', 650]] as $position => [$text, $size, $ink, $y]) {
                // El texto va en un archivo: así no hay que escapar acentos ni signos.
                file_put_contents("{$work}/{$position}.txt", $text);
                $layers[] = 'drawtext=fontfile='.self::FONT.":textfile={$work}/{$position}.txt:fontsize={$size}:fontcolor={$ink}:x=110:y={$y}"
                    .":alpha='min(1,max(0,(t-".($position * 0.3).")/0.6))'";
            }
            Process::timeout(120)->run(['ffmpeg', '-v', 'error', '-y',
                '-f', 'lavfi', '-i', 'color=c=0xF7F4EF:s=1280x720:d=8:r=30', '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo',
                '-vf', "drawbox=x=96:y=96:w=1088:h=3:color=0xB99058:t=fill,drawbox=x=0:y=465:w=1280:h=60:color={$color}:t=fill,".implode(',', $layers),
                '-c:v', 'libx264', '-preset', 'fast', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-t', '8', "{$work}/clip.mp4"])->throw();

            $video = new InstitutionVideo(['title' => $title, 'description' => $description]);
            $video->public_id = (string) Str::uuid();
            $video->institution_id = $institution->id;
            $video->created_by = $author;
            $video->original_bytes = filesize("{$work}/clip.mp4");
            $video->source_path = "videos/originals/{$institution->id}/{$video->public_id}.mp4";
            $video->consent_confirmed_at = now()->subDays($daysAgo);
            $video->created_at = now()->subDays($daysAgo);
            Storage::disk(ProcessInstitutionVideo::SOURCE_DISK)->put($video->source_path, file_get_contents("{$work}/clip.mp4"));
            $video->save();
            ProcessInstitutionVideo::dispatchSync($video->id);

            return $video->refresh()->status === VideoStatus::READY;
        } finally {
            File::deleteDirectory($work);
        }
    }
}
