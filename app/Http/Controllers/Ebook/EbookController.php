<?php

namespace App\Http\Controllers\Ebook;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\File;
use RuntimeException;
use App\Models\Ebook;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Label\Label;
use Endroid\QrCode\Logo\Logo;
use Endroid\QrCode\Writer\PngWriter;


class EbookController extends Controller
{
    protected $templatePath;
    protected $destinationPath;

    public function __construct() {
        $this->templatePath=storage_path('flipbooks/template/');
        $this->destinationPath=public_path('flipbooks/');
    
    }

    public function index()
    {
       return Inertia::render('Ebook/List',[
        'ebooks'=>Ebook::orderBy('created_at','desc')->get()
       ]);
    }
    public function create()
    {
        return Inertia::render('Ebook/Create',[

        ]);
    }


    public function store(Request $request)
    {
        ini_set('max_execution_time', 3600);
        $pdf = $this->validatedPdf($request, true);

        $data=[
            'original_filename'=>'MPU eBook',
            'title'=>$request->title,
            'qrcode_title'=>$request->qrcode_title,
            'description'=>$request->description,
            'date_start'=>$request->date_start??date('Y-m-d'),
            'date_end'=>$request->date_end,
            'remark'=>$request->remark,
            'published'=>$request->published,
            'template'=>$request->template??'book1'
        ];
        $ebook=Ebook::create($data);

        $this->create_flip_book($ebook, $pdf, $data['template']);
        $this->_generateQrCode($ebook);

        return redirect()->route('manage.ebooks.index');
    }
    public function update(Request $request, Ebook $ebook)
    {
        ini_set('max_execution_time', 3600);
        $pdf = $this->validatedPdf($request, false);

        $data=[
            'title'=>$request->title,
            'qrcode_title'=>$request->qrcode_title,
            'description'=>$request->description,
            'date_start'=>$request->date_start??date('Y-m-d'),
            'date_end'=>$request->date_end,
            'remark'=>$request->remark,
            'published'=>$request->published,
            'template'=>$request->template??'book1'
        ];
        $ebook->update($data);
        if ($pdf) {
            $this->create_flip_book($ebook, $pdf, $data['template']);
        }
        $this->_generateQrCode($ebook);
        return redirect()->back();
        // return redirect()->route('manage.ebooks.index');
    }

    public function show($id)
    {
        dd(auth()->user()->roles, auth()->user()->permissions, $id);
    }

    function create_flip_book($ebook, $file, $template='book1'){
        $bookPath = $this->destinationPath.$ebook->uid.'/';
        $filename = $this->pdfFilename($file);
        $ebook->original_filename = $filename;
        $ebook->save();

        $this->ensureTemplate($this->templatePath.$template, $bookPath);
        $file->move($bookPath, $filename);

        $pages = $this->convertPdf(
            $bookPath.'files/thumb',
            $bookPath.'files/mobile',
            $bookPath.$filename
        );
        $this->writePagesJs($bookPath, $pages, $ebook->title);

        return true;
    }

    protected function pdfFilename($file): string
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        if (!str_ends_with(strtolower($name), '.pdf')) {
            $name .= '.pdf';
        }
        return $name !== '.pdf' ? $name : 'book.pdf';
    }

    protected function ensureTemplate(string $fromPath, string $toPath): void
    {
        if (!is_dir($toPath.'mobile')) {
            File::copyDirectory($fromPath, $toPath);
            return;
        }
        File::cleanDirectory($toPath.'files/mobile');
        File::cleanDirectory($toPath.'files/thumb');
    }

    protected function writePagesJs(string $bookPath, int $pages, ?string $title): void
    {
        $content = "var total_page={$pages};\nvar book_title=".json_encode($title ?: 'demo', JSON_UNESCAPED_UNICODE).';';
        File::put($bookPath.'mobile/javascript/pages.js', $content);
    }

    protected function validatedPdf(Request $request, bool $required)
    {
        $uploaded = $request->file('file');
        if ($uploaded && ! is_array($uploaded)) {
            $request->files->set('file', [$uploaded]);
        }

        $request->validate([
            'file' => [$required ? 'required' : 'nullable', 'array', 'max:1'],
            'file.*' => ['file', 'mimes:pdf', 'max:20480'],
        ], [
            'file.required' => '請選擇 PDF',
            'file.*.mimes' => '只可上傳 PDF',
            'file.*.max' => 'PDF 不可超過 20MB',
        ]);

        $files = $request->file('file');

        return is_array($files) ? ($files[0] ?? null) : null;
    }

    protected function convertUrl(): string
    {
        return (string) config('services.pdf2img.url', 'http://http://172.25.5.36:3030/:3030/convert');
    }

    public function workerHealth()
    {
        $healthUrl = preg_replace('#/convert$#', '/health', $this->convertUrl());
        $ch = curl_init($healthUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $output = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $ok = $error === '' && $status === 200;
        $detail = e($error !== '' ? $error : (string) $output);
        $label = $ok ? 'Worker is reachable' : 'Worker is not reachable';
        $color = $ok ? '#0a7a32' : '#a40000';

        return response('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>PDF worker</title></head><body style="font-family:sans-serif;max-width:42rem;margin:2rem auto">'
            .'<h1 style="color:'.$color.'">'.$label.'</h1>'
            .'<p>Checked from inside the app: <code>'.e($healthUrl).'</code></p>'
            .'<p>HTTP '.$status.'</p>'
            .'<pre>'.$detail.'</pre>'
            .'<p><code>http://venus.mpu.edu.mo:3030/health</code> is not published. Use this page instead.</p>'
            .'</body></html>');
    }

    protected function convertPdf(string $thumbPath, string $pagePath, string $pdfPath): int
    {
        // dd($this->convertUrl(),$thumbPath,$pagePath,$pdfPath);
        $ch = curl_init($this->convertUrl());
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'thumb' => $thumbPath,
                'folder' => $pagePath,
                'pdf' => $pdfPath,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3600,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $output = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // dd($output,$error,$status);
        curl_close($ch);

        $json = json_decode($output ?: '', true);
        $pages = (int) ($json['pages'] ?? 0);
        if ($error || $status !== 200 || $pages < 1) {
            throw new RuntimeException($error ?: 'Flipbook conversion failed.');
        }
        return $pages;
    }

    public function _generateQrCode($ebook){
        // Create generic logo
        $logo = new Logo(
            path: storage_path('/app/public/images/mpu_logo.png'),
            resizeToWidth: 50,
            punchoutBackground: true
        );
        $label = new Label(
            text: $ebook->qrcode_title ?: $ebook->title ?: 'MPU',
            textColor: new Color(0,102,51)
        );
        
        $url=env('APP_URL').'/flipbooks/'.$ebook->uid;
        $qrcode=QrCode::create($url)->setSize(300)->setMargin(10);
        $writer=new PngWriter();
        $result=$writer->write($qrcode,$logo,$label);
        $filePath=$this->destinationPath.$ebook->uid;
        File::ensureDirectoryExists($filePath);
        file_put_contents($filePath.'/qrcode.png',$result->getString());
        return true;
    }

    public function ebookShelf()
    {
       return Inertia::render('Ebook/Shelf',[
        'ebooks'=>Ebook::where('published',true)->orderBy('date_start','desc')->get()
       ]);
    }

    public function help()
    {
       return Inertia::render('Ebook/Help',[
        
       ]);
    }

}
