<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Prévia não persistente da nova composição de fatura.
 *
 * Uso:
 * php index.php faturamento_v2_cli gerar 2026-10-01 2026-10-31 [id_cliente]
 */
class Faturamento_v2_cli extends CI_Controller{
    public function __construct(){
        parent::__construct();

        if(!$this->input->is_cli_request()){
            show_404();
            exit;
        }
    }

    /**
     * Gera apenas uma prévia JSON. Esta rotina não grava fatura, item, boleto
     * nem qualquer registro de auditoria.
     */
    public function gerar(){
        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $inicio = $this->normalizar_data($this->uri->segment(3));
        $fim = $this->normalizar_data($this->uri->segment(4));
        $id_cliente = (int) $this->uri->segment(5);

        if($inicio===null || $fim===null || $inicio>$fim){
            $this->saida(array(
                'status' => 'erro',
                'mensagem' => 'Informe inicio e fim no formato YYYY-MM-DD. Ex.: php index.php faturamento_v2_cli gerar 2026-10-01 2026-10-31 [id_cliente]'
            ));
            return;
        }

        $lancamentos = $this->retornar_lancamentos($inicio, $fim, $id_cliente)->result();
        $resultado = array(
            'status' => 'preview',
            'persistencia' => false,
            'periodo' => array('inicio'=>$inicio, 'fim'=>$fim),
            'filtro_id_cliente' => $id_cliente>0 ? $id_cliente : null,
            'fontes_incluidas' => array(
                'consulta_gerada (produto comercial do fluxo novo)',
                'consulta_efetuada (cadastros e veiculares legados sem item vinculado)',
                'consulta_veicular',
                'carta',
                'negativacao',
                'negativacao_baixa'
            ),
            'criterios_de_inclusao' => array(
                'somente clientes ativos e não consultores',
                'clientes de matriz e clientes de franquias com gerar_boleto_matriz=1',
                'somente lançamentos com valor de venda maior que zero'
            ),
            'fontes_ainda_excluidas' => array('NR-1'),
            'totais' => array('clientes'=>0, 'lancamentos'=>0, 'valor'=>0.0),
            'clientes' => array()
        );

        foreach($lancamentos as $lancamento){
            $id = (int) $lancamento->id_cliente_fk;
            if(!isset($resultado['clientes'][$id])){
                $resultado['clientes'][$id] = array(
                    'id_cliente' => $id,
                    'cliente' => $lancamento->cliente,
                    'totais' => array('lancamentos'=>0, 'valor'=>0.0),
                    'resumo_por_produto' => array(),
                    'itens' => array()
                );
            }

            $valor = (float) $lancamento->valor;
            $detalhes = $this->produto_permite_agregados($lancamento)
                ? $this->formatar_detalhes_compostos(isset($lancamento->detalhes) ? $lancamento->detalhes : '')
                : array();
            $nome = $this->nome_comercial($lancamento);
            if(!empty($detalhes)){
                $nome .= ' (+ '.implode(' + ', $detalhes).')';
            }
            $item = array(
                'origem' => $lancamento->origem,
                'origem_id' => (int) $lancamento->origem_id,
                'codigo' => $lancamento->codigo,
                'nome' => $nome,
                'descricao' => $lancamento->entrada,
                'conteudo' => empty($detalhes) ? null : implode(', ', $detalhes),
                'valor' => round($valor, 2),
                'data' => $lancamento->data
            );

            $resultado['clientes'][$id]['itens'][] = $item;
            $resultado['clientes'][$id]['totais']['lancamentos']++;
            $resultado['clientes'][$id]['totais']['valor'] += $valor;

            $chave = $lancamento->origem.'|'.$lancamento->codigo.'|'.$nome.'|'.number_format($valor, 2, '.', '');
            if(!isset($resultado['clientes'][$id]['resumo_por_produto'][$chave])){
                $resultado['clientes'][$id]['resumo_por_produto'][$chave] = array(
                    'origem' => $lancamento->origem,
                    'codigo' => $lancamento->codigo,
                    'nome' => $nome,
                    'valor_unitario' => round($valor, 2),
                    'quantidade' => 0,
                    'valor_total' => 0.0
                );
            }
            $resultado['clientes'][$id]['resumo_por_produto'][$chave]['quantidade']++;
            $resultado['clientes'][$id]['resumo_por_produto'][$chave]['valor_total'] += $valor;

            $resultado['totais']['lancamentos']++;
            $resultado['totais']['valor'] += $valor;
        }

        foreach($resultado['clientes'] as &$cliente){
            $cliente['totais']['valor'] = round($cliente['totais']['valor'], 2);
            foreach($cliente['resumo_por_produto'] as &$resumo){
                $resumo['valor_total'] = round($resumo['valor_total'], 2);
            }
            unset($resumo);
            $cliente['resumo_por_produto'] = array_values($cliente['resumo_por_produto']);
        }
        unset($cliente);

        $resultado['clientes'] = array_values($resultado['clientes']);
        $resultado['totais']['clientes'] = count($resultado['clientes']);
        $resultado['totais']['valor'] = round($resultado['totais']['valor'], 2);

        $this->saida($resultado);
    }

    /**
     * Cria uma fatura de TESTE para validar o PDF/tela usando a composição V2.
     * Não gera boleto e não consome crédito, débito ou qualquer saldo do cliente.
     *
     * Uso:
     * php index.php faturamento_v2_cli gerar_teste [id_cliente] [inicio] [fim]
     */
    public function gerar_teste(){
        set_time_limit(0);
        ini_set('memory_limit', '512M');

        $id_cliente = (int) $this->uri->segment(3);
        $inicio = $this->normalizar_data($this->uri->segment(4));
        $fim = $this->normalizar_data($this->uri->segment(5));
        if($id_cliente<=0 || $inicio===null || $fim===null || $inicio>$fim){
            $this->saida(array('status'=>'erro', 'mensagem'=>'Uso: php index.php faturamento_v2_cli gerar_teste [id_cliente] [inicio] [fim]'));
            return;
        }

        $cliente = $this->db->select('id_cliente, mensalidade, franquia, dia_vencimento')
            ->where('id_cliente', $id_cliente)->get('cliente')->row();
        if($cliente===null){
            $this->saida(array('status'=>'erro', 'mensagem'=>'Cliente não encontrado.'));
            return;
        }

        $nome_teste = 'TESTE V2 - Mensalidade + Consumo ('.date('m/Y', strtotime($fim)).')';
        $existente = $this->db->where(array(
            'id_cliente_fk'=>$id_cliente,
            'inicio'=>$inicio,
            'fim'=>$fim,
            'nome'=>$nome_teste
        ))->count_all_results('fatura');
        if($existente>0){
            $this->saida(array('status'=>'erro', 'mensagem'=>'Já existe uma fatura-teste V2 para este cliente e período.'));
            return;
        }

        $lancamentos = $this->retornar_lancamentos($inicio, $fim, $id_cliente)->result();
        $itens = array();
        $consumo = 0.0;
        foreach($lancamentos as $lancamento){
            $detalhes = $this->produto_permite_agregados($lancamento)
                ? $this->formatar_detalhes_compostos(isset($lancamento->detalhes) ? $lancamento->detalhes : '')
                : array();
            $nome = $this->nome_comercial($lancamento);
            if(!empty($detalhes)){
                $nome .= ' (+ '.implode(' + ', $detalhes).')';
            }
            $valor = round((float)$lancamento->valor, 2);
            $itens[] = array(
                'id_cliente_fk'=>$id_cliente,
                'nome'=>$nome,
                'descricao'=>$lancamento->entrada,
                'conteudo'=>empty($detalhes) ? null : implode(', ', $detalhes),
                'grupo'=>$lancamento->origem,
                'valor'=>$valor,
                'data'=>$lancamento->data
            );
            $consumo += $valor;
        }
        $consumo = round($consumo, 2);
        $mensalidade = round((float)$cliente->mensalidade, 2);
        $franquia = round((float)$cliente->franquia, 2);
        $valor = round($mensalidade + max(0, $consumo - $franquia), 2);
        $vencimento = date('Y-m-', strtotime($fim)).str_pad((int)$cliente->dia_vencimento, 2, '0', STR_PAD_LEFT);

        $this->db->trans_begin();
        try{
            $this->db->insert('fatura', array(
                'id_cliente_fk'=>$id_cliente,
                'nome'=>$nome_teste,
                'inicio'=>$inicio,
                'fim'=>$fim,
                'tipo'=>'Teste V2',
                'mensalidade'=>$mensalidade,
                'franquia'=>$franquia,
                'consumo'=>$consumo,
                'valor'=>$valor,
                'vencimento'=>$vencimento,
                'faturado'=>0,
                'credito'=>0,
                'debito'=>0
            ));
            $id_fatura = (int)$this->db->insert_id();
            foreach($itens as &$item){
                $item['id_fatura_fk'] = $id_fatura;
            }
            unset($item);
            if(!empty($itens)){
                $this->db->insert_batch('fatura_item', $itens);
            }
            if($this->db->trans_status()===false){
                throw new Exception('Falha ao gravar a fatura-teste.');
            }
            $this->db->trans_commit();
            $this->saida(array(
                'status'=>'ok',
                'fatura_teste'=>true,
                'id_fatura'=>$id_fatura,
                'periodo'=>array('inicio'=>$inicio, 'fim'=>$fim),
                'vencimento'=>$vencimento,
                'lancamentos'=>count($itens),
                'mensalidade'=>$mensalidade,
                'franquia'=>$franquia,
                'consumo'=>$consumo,
                'valor'=>$valor,
                'boleto_gerado'=>false,
                'saldo_cliente_alterado'=>false
            ));
        }catch(Exception $e){
            $this->db->trans_rollback();
            $this->saida(array('status'=>'erro', 'mensagem'=>$e->getMessage()));
        }
    }

    private function retornar_lancamentos($inicio, $fim, $id_cliente=0){
        $inicio .= ' 00:00:00';
        $fim .= ' 23:59:59';

        $join_franquia = '';
        $filtro_franquia = 'tbcliente.id_franquia_fk = 0';
        if($this->db->field_exists('gerar_boleto_matriz', 'franquia_configuracao')){
            $join_franquia = 'LEFT JOIN franquia_configuracao tbfranquia_configuracao ON tbfranquia_configuracao.id_franquia_fk = tbcliente.id_franquia_fk ';
            $filtro_franquia = '(tbcliente.id_franquia_fk = 0 OR tbfranquia_configuracao.gerar_boleto_matriz = 1)';
        }

        $sql  = 'SELECT tbmain.*, COALESCE(NULLIF(tbcliente.nome_ou_fantasia, ""), NULLIF(tbcliente.razao_social, ""), CONCAT("Cliente ", tbmain.id_cliente_fk)) AS cliente ';
        $sql .= 'FROM ( ';
        $sql .= 'SELECT cg.id_cliente_fk, "consulta_gerada" AS origem, cg.id_consulta_gerada AS origem_id, cg.produto_slug AS codigo, COALESCE(NULLIF(cg.nome, ""), cg.produto_slug) AS nome, CONCAT("CPF/CNPJ: ", cg.documento) AS entrada, cg.valor, cg.criado_em AS data, (SELECT GROUP_CONCAT(DISTINCT cgi.slug ORDER BY cgi.ordem SEPARATOR ",") FROM consulta_gerada_item cgi WHERE cgi.id_consulta_gerada_fk = cg.id_consulta_gerada AND cgi.papel LIKE "agregado_%") AS detalhes ';
        $sql .= 'FROM consulta_gerada cg WHERE cg.criado_em BETWEEN ? AND ? AND cg.valor > 0 ';
        $sql .= 'UNION ALL ';
        $sql .= 'SELECT ce.id_cliente_fk, "consulta_efetuada_legado" AS origem, ce.id_consulta_efetuada AS origem_id, ce.slug AS codigo, COALESCE(NULLIF(ce.nome, ""), ce.slug) AS nome, ce.pesquisa AS entrada, ce.valor, ce.criado_em AS data, NULL AS detalhes ';
        $sql .= 'FROM consulta_efetuada ce WHERE ce.criado_em BETWEEN ? AND ? AND ce.valor > 0 ';
        $sql .= 'AND (ce.slug LIKE "cadastro%" OR ce.slug LIKE "veicular%") ';
        $sql .= 'AND ce.slug NOT IN ("cadastroendereco", "cadastroenderecopj") ';
        $sql .= 'AND NOT EXISTS (SELECT 1 FROM consulta_gerada_item cgi WHERE cgi.id_consulta_efetuada_fk = ce.id_consulta_efetuada) ';
        $sql .= 'UNION ALL ';
        $sql .= 'SELECT cv.id_cliente_fk, "consulta_veicular" AS origem, cv.id_consulta_veicular AS origem_id, "veicular" AS codigo, "+ Credito Veicular" AS nome, "" AS entrada, cv.valor, cv.criado_em AS data, NULL AS detalhes ';
        $sql .= 'FROM consulta_veicular cv WHERE cv.criado_em BETWEEN ? AND ? AND cv.valor > 0 ';
        $sql .= 'UNION ALL ';
        $sql .= 'SELECT ca.id_cliente_fk, "carta" AS origem, ca.id_carta AS origem_id, "carta" AS codigo, "+ Credito Carta Extra Judicial" AS nome, CONCAT("CPF/CNPJ: ", ca.cpf_cnpj) AS entrada, ca.valor_carta AS valor, ca.criado_em AS data, NULL AS detalhes ';
        $sql .= 'FROM carta ca WHERE ca.criado_em BETWEEN ? AND ? AND ca.valor_carta > 0 ';
        $sql .= 'UNION ALL ';
        $sql .= 'SELECT ne.id_cliente_fk, "negativacao" AS origem, ne.id_negativacao AS origem_id, ne.slug AS codigo, "+ Credito Negativacao" AS nome, CONCAT("CPF/CNPJ: ", ne.cpf_cnpj) AS entrada, ne.valor, ne.criado_em AS data, NULL AS detalhes ';
        $sql .= 'FROM negativacao ne WHERE ne.criado_em BETWEEN ? AND ? AND ne.valor > 0 ';
        $sql .= 'UNION ALL ';
        $sql .= 'SELECT ba.id_cliente_fk, "negativacao_baixa" AS origem, ba.id_negativacao_baixa AS origem_id, ba.slug AS codigo, "+ Credito Baixa" AS nome, CONCAT("CPF/CNPJ: ", ba.cpf_cnpj) AS entrada, ba.valor, ba.criado_em AS data, NULL AS detalhes ';
        $sql .= 'FROM negativacao_baixa ba WHERE ba.criado_em BETWEEN ? AND ? AND ba.valor > 0 ';
        $sql .= ') tbmain LEFT JOIN cliente tbcliente ON tbcliente.id_cliente = tbmain.id_cliente_fk ';
        $sql .= $join_franquia;
        $sql .= 'WHERE tbmain.id_cliente_fk > 4 AND tbcliente.status = 1 AND tbcliente.consultor = 0 AND '.$filtro_franquia.' ';

        $binds = array(
            $inicio, $fim,
            $inicio, $fim,
            $inicio, $fim,
            $inicio, $fim,
            $inicio, $fim,
            $inicio, $fim
        );
        if($id_cliente>0){
            $sql .= 'AND tbmain.id_cliente_fk = ? ';
            $binds[] = $id_cliente;
        }
        $sql .= 'ORDER BY tbmain.id_cliente_fk ASC, tbmain.data ASC, tbmain.origem ASC, tbmain.origem_id ASC';

        return $this->db->query($sql, $binds);
    }

    private function normalizar_data($data){
        if($data===null || trim($data)==='') return null;
        $data = trim($data);
        $objeto = DateTime::createFromFormat('Y-m-d', $data);
        if($objeto instanceof DateTime && $objeto->format('Y-m-d')===$data) return $data;
        return null;
    }

    private function formatar_detalhes_compostos($slugs){
        $rotulos = array(
            'cadastroendereco' => 'Endereço',
            'cadastroenderecopj' => 'Endereço',
            'creditoprotestopf' => 'Protesto',
            'creditoprotestopj' => 'Protesto',
            'creditoscorepf' => 'Score',
            'creditoscorepj' => 'Score'
        );
        $itens = array();
        foreach(explode(',', (string)$slugs) as $slug){
            $slug = trim($slug);
            if(isset($rotulos[$slug]) && !in_array($rotulos[$slug], $itens, true)){
                $itens[] = $rotulos[$slug];
            }
        }
        return $itens;
    }

    private function produto_permite_agregados($lancamento){
        if(!isset($lancamento->origem) || $lancamento->origem !== 'consulta_gerada'){
            return false;
        }

        return in_array($lancamento->codigo, array(
            'creditoccf',
            'creditoccfpj',
            'creditovarejo',
            'creditovarejopj',
            'creditopefin',
            'creditopefinpj',
            'creditopefin+creditovarejo',
            'creditopefinpj+creditovarejopj'
        ), true);
    }

    /**
     * Os nomes gravados nos históricos podem ser técnicos ou legados. A fatura
     * deve usar a mesma nomenclatura que o cliente vê ao selecionar a consulta.
     */
    private function nome_comercial($lancamento){
        if(strpos($lancamento->codigo, 'veicularcrvle')===0){
            return '+ Crédito Emissão CRLV';
        }

        $nomes = array(
            'creditoccf' => '+ Crédito Cheque Analítica PF',
            'creditovarejo' => '+ Crédito Varejo PF',
            'creditopefin' => '+ Crédito Pefin PF',
            'creditopefinvarejo' => '+ Crédito Pefin + Varejo PF',
            'creditopefin+creditovarejo' => '+ Crédito Pefin + Varejo PF',
            'creditoscorepluspf' => '+ Crédito Score Plus PF',
            'creditoscorecompletopf' => '+ Crédito CPF Total',
            'creditorelatopf' => '+ Crédito Relato PF',
            'creditolimitepf' => '+ Crédito Relato PF',
            'creditobrpf' => '+ Crédito BR PF',
            'creditoprocessospf' => '+ Crédito Processos PF',
            'creditoscrpf' => '+ Crédito SCR PF',
            'creditoccfpj' => '+ Crédito Cheque Analítica PJ',
            'creditovarejopj' => '+ Crédito Varejo PJ',
            'creditopefinpj' => '+ Crédito Pefin PJ',
            'creditopefinvarejopj' => '+ Crédito Pefin + Varejo PJ',
            'creditopefinpj+creditovarejopj' => '+ Crédito Pefin + Varejo PJ',
            'creditoscorepluspj' => '+ Crédito Score Plus PJ',
            'creditoscorecompletopj' => '+ Crédito CNPJ Total',
            'creditorelatopj' => '+ Crédito Relato PJ',
            'creditolimitepj' => '+ Crédito Relato PJ',
            'creditobrpj' => '+ Crédito BR PJ',
            'creditoprocessospj' => '+ Crédito Processos PJ',
            'creditoscrpj' => '+ Crédito SCR PJ',
            'cadastrocpf' => '+ Crédito Localiza CPF/CNPJ por Nome',
            'cadastroendereco' => '+ Crédito Localiza Endereço por CPF',
            'cadastroenderecopj' => '+ Crédito Localiza Endereço por CNPJ',
            'cadastrotelefone' => '+ Crédito Localizar por Telefone',
            'cadastrocep' => '+ Crédito Localiza CEP',
            'cadastroantecedentescriminais' => '+ Crédito Antecedentes Criminais',
            'cadastrolocalizaveiculopf' => '+ Crédito Localiza Veículo PF',
            'cadastrolocalizaveiculopj' => '+ Crédito Localiza Veículo PJ',
            'creditoprotestopf' => '+ Crédito Protesto PF',
            'creditoprotestopj' => '+ Crédito Protesto PJ',
            'veicularproprietarios' => '+ Crédito Localiza Proprietários',
            'veicular' => '+ Crédito Veicular'
        );

        return isset($nomes[$lancamento->codigo]) ? $nomes[$lancamento->codigo] : $lancamento->nome;
    }

    private function saida($dados){
        echo json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT).PHP_EOL;
    }
}
