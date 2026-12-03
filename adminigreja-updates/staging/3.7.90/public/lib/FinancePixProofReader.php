<?php
declare(strict_types=1);

/**
 * Non-AI Pix receipt extraction for text produced by local OCR.
 * This class is deliberately limited to PIX payment confirmations; it never
 * invents a bank reference, merchant CPF/CNPJ or an accounting category.
 */
final class FinancePixProofReader
{
    private static function fold(string $value): string
    {
        return strtr(mb_strtoupper($value,'UTF-8'),[
            'Á'=>'A','À'=>'A','Â'=>'A','Ã'=>'A','Ä'=>'A','É'=>'E','Ê'=>'E',
            'Í'=>'I','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ú'=>'U','Ü'=>'U','Ç'=>'C',
        ]);
    }

    public static function detect(string $text): bool
    {
        $upper=self::fold($text);
        return (str_contains($upper,'PIX') &&
            (str_contains($upper,'COMPROVANTE')||str_contains($upper,'TRANSFERIDO')
                ||str_contains($upper,'TRANSACAO')||str_contains($upper,'TRANSAÇAO')))
            ||(preg_match('/\\b(?:COMPROVANTE|RECIBO)\\b/u',$upper)===1
                && preg_match('/\\b(?:TRANSFERENCIA|TRANSFERIDO|TED|DOC)\\b/u',$upper)===1)
            ||preg_match('/\\b(?:ID\\s+DA\\s+TRANSA[ÇCG][ÃA]O|ID\\s+PIX)\\b/iu',$text)===1;
    }

    /** Parties may be printed inline, beneath "Nome", or as multi-line bank sections. */
    private static function party(array $lines,string $label): ?string
    {
        $labels=$label==='RECEBEDOR'
            ?'(?:RECEBEDOR(?:A)?|BENEFICI[ÁA]RI[OA]|FAVORECID[OA]|DESTINAT[ÁA]RI[OA]|QUEM\s+RECEBEU)'
            :'(?:PAGADOR(?:A)?|REMETENTE|ORIGEM|QUEM\s+PAGOU)';
        $stop='/^(?:CPF|CNPJ|INSTITUI[ÇC][ÃA]O|BANCO|AG[ÊE]NCIA|CONTA|CHAVE\s+PIX|VALOR|DATA|HORA|ID\b|TIPO\s+DE\s+CONTA|COMPROVANTE|PAGADOR|RECEBEDOR|BENEFICI[ÁA]RIO|FAVORECIDO|DESTINAT[ÁA]RIO|ENDERE[ÇC]O)/iu';
        foreach($lines as $i=>$line){
            $line=trim($line);
            if(!preg_match('/^(?:DADOS?\s+(?:DO|DA)\s+)?'.$labels.'\s*(?::|[-–])?\s*(.*)$/iu',$line,$m))continue;
            $tail=trim((string)$m[1]);
            if(preg_match('/^(?:NOME|NOME\s+COMPLETO)\s*[:\-]?\s*(.*)$/iu',$tail,$n))$tail=trim($n[1]);
            $candidates=[];
            if($tail!=='')$candidates[]=$tail;
            for($j=$i+1;$j<min(count($lines),$i+5)&&count($candidates)<2;$j++){
                $next=trim((string)$lines[$j]);
                if(preg_match($stop,$next))break;
                if(preg_match('/^(?:NOME|NOME\s+COMPLETO)\s*[:\-]?\s*(.*)$/iu',$next,$n)){
                    $next=trim($n[1]);if($next==='')continue;
                }
                if($next!==''&&preg_match('/[\p{L}]/u',$next))$candidates[]=$next;
            }
            foreach($candidates as $candidate){
                $candidate=trim(preg_replace('/\s+/u',' ',$candidate)??'');
                if(mb_strlen($candidate)<4||mb_strlen($candidate)>190)continue;
                if(!preg_match('/[\p{L}]{2,}/u',$candidate))continue;
                if(preg_match('/^(?:NOME|BANCO|PIX|CHAVE|PAGAMENTO|TRANSFER[ÊE]NCIA|N[ÃA]O\s+INFORMADO)/iu',$candidate))continue;
                if(preg_match('/(?:\d{3}[.\s]?\d{3}[.\s]?\d{3}|R\s*\$)/u',$candidate))continue;
                return $candidate;
            }
        }
        return null;
    }

    private static function printedPaymentDate(array $lines): ?array
    {
        // "Gerado em" is not the transaction date: never use it.
        $labels='(?:TRANSFERID[AO]|REALIZAD[AO]|PAGO|ENVIADO|RECEBIDO|EFETUAD[AO]|CONCLU[ÍI]D[AO])\s+EM'
              .'|(?:DATA\s+(?:DA\s+|DO\s+)?(?:TRANSA[ÇC][ÃA]O|TRANSFER[ÊE]NCIA|PAGAMENTO|PIX|OPERA[ÇC][ÃA]O)|DATA\s*[:\-])'
              .'|(?:DIA\s+DO\s+PAGAMENTO)';
        for($i=0;$i<count($lines);$i++){
            $line=trim($lines[$i]);
            $u=self::fold($line);
            if(preg_match('/(?:GERAD[AO]|EMITID[AO]\s+PELO\s+APLICATIVO|IMPRESS[AO])\s+EM/u',$u))continue;
            if(!preg_match('/'.$labels.'/iu',$u))continue;
            $candidates=[$line];
            if($i+1<count($lines))$candidates[]=$lines[$i+1];
            foreach($candidates as $candidate){
                $date=null;
                if(preg_match('/(?<!\d)(\d{4})-(\d{2})-(\d{2})(?!\d)/u',$candidate,$m)){
                    if(checkdate((int)$m[2],(int)$m[3],(int)$m[1]))$date=sprintf('%04d-%02d-%02d',(int)$m[1],(int)$m[2],(int)$m[3]);
                }elseif(preg_match('/(?<!\d)(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2,4})(?!\d)/u',$candidate,$m)){
                    $year=(int)$m[3];if($year<100)$year+=2000;
                    if($year>=2000&&checkdate((int)$m[2],(int)$m[1],$year))$date=sprintf('%04d-%02d-%02d',$year,(int)$m[2],(int)$m[1]);
                }
                if($date===null)continue;
                $time=null;
                if(preg_match('/(?:\b|[àa]s?\s+)(\d{1,2}):(\d{2})(?::(\d{2}))?/iu',$candidate,$h)
                    && (int)$h[1]<24 && (int)$h[2]<60){
                    $time=sprintf('%02d:%02d:%02d',(int)$h[1],(int)$h[2],(int)($h[3]??0));
                }
                return [$date,$time,$i];
            }
        }
        return null;
    }

    private static function bankId(string $text,array &$warnings): ?string
    {
        // A real Pix EndToEnd ID is exactly E + eight digits + 23 alnum.
        // Search strict IDs anywhere (OCR may reorder columns and labels).
        if(preg_match('/(?<![A-Z0-9])E[0-9]{8}[A-Z0-9]{23}(?![A-Z0-9])/iu',$text,$found)){
            $candidate=strtoupper($found[0]);
            if(FinanceFiscalScan::isPixE2E($candidate))return $candidate;
        }
        // Common optical ambiguity: text printed E... appears as £...
        // Only correct the leading glyph if the bank reference label is also
        // present nearby. Never alter interior characters of bank IDs.
        if(!preg_match('/\bID\s*(?:DA\s*)?(?:TRANSA\S{1,16}|PIX)\b/iu',$text,$label,PREG_OFFSET_CAPTURE))
            return null;
        if(preg_match_all('/[£€][0-9]{8}[A-Z0-9]{23}/iu',$text,$matches,PREG_OFFSET_CAPTURE)){
            foreach($matches[0] as [$printed,$offset]){
                if(abs($offset-$label[0][1])>210)continue;
                $candidate='E'.strtoupper(mb_substr($printed,1));
                if(FinanceFiscalScan::isPixE2E($candidate)){
                    $warnings[]='Primeira letra do ID Pix corrigida após OCR (E parecia £). Confira os 32 caracteres no comprovante.';
                    return $candidate;
                }
            }
        }
        return null;
    }

    public static function extract(string $text): ?array
    {
        if(!self::detect($text))return null;
        $text=mb_substr(str_replace(["\r\n","\r"],"\n",$text),0,60000);
        $lines=array_values(array_filter(array_map('trim',preg_split('/\n/u',$text)?:[]),static fn($v)=>$v!==''));
        $upper=self::fold($text);
        $warnings=[];
        $direction=null;
        if(preg_match('/(?:COMPROVANTE\s+DE\s+ENVIO\s+PIX|PIX\s+ENVIADO|PIX\s+ENVIADA|TRANSFERIDO\s+EM)/u',$upper)){
            $direction='expense';
        }elseif(preg_match('/(?:COMPROVANTE\s+DE\s+RECEBIMENTO\s+PIX|PIX\s+RECEBIDO|PIX\s+RECEBIDA)/u',$upper)){
            $direction='income';
        }

        $isPix=str_contains($upper,'PIX');
        // Crucial: an isolated "R$ 2.172,03" underneath the Pix title is
        // the amount. The generic fiscal parser used to miss this layout.
        $amount=null;
        foreach($lines as $line){
            if(preg_match('/(?:^|\s)R\s*[$S]\s*([\d]{1,3}(?:\.[\d]{3})*,[\d]{2}|[\d]+,[\d]{2})\b/iu',$line,$m)){
                $amount=FinanceFiscalScan::money($m[1]);if($amount!==null)break;
            }
        }
        if($amount===null){
            foreach($lines as $line){
                if(preg_match('/(?:VALOR\s+(?:PIX|TRANSFERIDO|RECEBIDO|ENVIADO|DA\s+TRANSACAO|DA\s+TRANSFERENCIA)|TOTAL\s+(?:PAGO|RECEBIDO))\s*[:\-]?\s*(?:R\s*[$S]\s*)?([\d.,]+)/iu',self::fold($line),$m)){
                    $amount=FinanceFiscalScan::money($m[1]);if($amount!==null)break;
                }
            }
        }

        // A data só é aceita quando vinculada ao evento do pagamento.
        $printed=self::printedPaymentDate($lines);
        [$date,$time,$paymentLine]=$printed??[null,null,null];
        if($date===null)$warnings[]='Data do pagamento não encontrada com segurança. Não confundir com horário de geração do PDF.';
        if($amount===null)$warnings[]='Valor Pix não reconhecido com segurança. Confira manualmente.';

        $receiver=self::party($lines,'RECEBEDOR');
        $payer=self::party($lines,'PAGADOR');
        $counterparty=$direction==='expense'?$receiver:($direction==='income'?$payer:null);
        if($counterparty===null)$warnings[]='Nome do pagador ou recebedor não identificado com segurança. Confira antes de lançar.';
        if(!$direction)$warnings[]='Não foi possível identificar se o Pix foi enviado ou recebido. Selecione Entrada/Saída manualmente.';

        $bankId=self::bankId($text,$warnings);
        if(!$bankId)$warnings[]='ID EndToEnd Pix não confirmado. Confira no rodapé; o sistema usará um ID interno do arquivo apenas para detectar a mesma cópia.';

        $memo=null;
        if($paymentLine!==null){
            foreach(array_slice($lines,$paymentLine+1,3) as $line){
                $u=self::fold($line);
                if(preg_match('/^(?:COMPROVANTE|RECEBEDOR|PAGADOR|ID\s+DA|CONFERENCIA|GERADO|[0-9*\/.]+)/u',$u))break;
                if(preg_match('/[\p{L}]/u',$line)&&mb_strlen($line)>4&&mb_strlen($line)<145){
                    $memo=trim($line);break;
                }
            }
        }
        $description=($direction==='expense'?($isPix?'Pix enviado':'Transferência enviada'):($direction==='income'?($isPix?'Pix recebido':'Transferência recebida'):($isPix?'Comprovante Pix':'Comprovante de transferência')));
        if($memo)$description.=' — '.$memo;
        elseif($counterparty)$description.=' — '.$counterparty;

        return [
            'document_type'=>'proof','direction'=>$direction,
            'amount'=>$amount,'date'=>$date,'payment_time'=>$time,
            'issuer'=>$counterparty,'receiver'=>$receiver,'payer'=>$payer,
            'issuer_tax_id'=>null, // masked CNPJ is NOT a valid complete tax ID
            'payment_method'=>$isPix?'PIX manual':'Transferência','bank_reference'=>$bankId,
            'bank_reference_type'=>$bankId?'pix_e2e':null,
            'document_number'=>$bankId,'short_number'=>null,'access_key'=>null,
            'description'=>mb_substr($description,0,255),'category'=>null,
            'bank_name'=>str_contains($upper,'SICOOB')?'Sicoob':null,
            'warnings'=>$warnings,
            'confidence'=>($amount!==null && $date!==null && $bankId!==null && $counterparty!==null)
                ?'high':($amount!==null && $date!==null?'medium':'low'),
        ];
    }
}
