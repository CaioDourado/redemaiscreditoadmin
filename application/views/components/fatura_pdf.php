<h5 style="margin-bottom: 0;"><?php echo $cliente->nome_ou_fantasia; ?></h5>
<p style="margin:0; font-size: 10px"><?php echo $cliente->logradouro.' '.$cliente->numero.', '.$cliente->complemento; ?></p>
<p style="margin:0; font-size: 10px"><?php echo $cliente->bairro; ?></p>
<p style="margin:0; font-size: 10px"><?php echo $cliente->cep.' '.$cliente->cidade.' '.$cliente->uf; ?></p>

<table class="table-fatura-header">
    <thead>
        <tr>
            <th style="text-align: left">Período de uso</th>
            <th>Vencimento</th>
            <th style="text-align: right">Valor</th>
        </tr>
    </thead>
    <tbody>
        <tr>
            <td>de <?php echo data_pt($fatura->inicio,false) ?> a <?php echo data_pt($fatura->fim,false); ?></td>
            <td style="text-align: center;"><?php echo data_pt($fatura->vencimento,false); ?></td>
            <td style="text-align: right;"><?php echo dinheiro($fatura->valor); ?></td>
        </tr>
    </tbody>
</table>

<table style="width: 100%; border-collapse: collapse; margin-top: 8px; font-size: 11px;">
    <tbody>
        <tr>
            <td style="padding: 2px 0;"><strong>Mensalidade</strong></td>
            <td style="padding: 2px 0; text-align: right;"><?php echo dinheiro($fatura->mensalidade); ?></td>
        </tr>
        <tr>
            <td colspan="2" style="border-top: 1px dashed #000; height: 3px; padding: 0;"></td>
        </tr>
        <tr>
            <td style="padding: 2px 0;"><strong>Franquia (Crédito)</strong></td>
            <td style="padding: 2px 0; text-align: right;"><?php echo dinheiro($fatura->franquia); ?></td>
        </tr>
    </tbody>
</table>

<!--h5 style="margin-top: 20px;font-family: Verdana,sans-serif;">Detalhamento de Fatura : <span style="font-weight: 100;"><?php echo $fatura->nome; ?></span></h5-->

<h5 style="margin: 18px 0 6px; font-family: Verdana,sans-serif;">Resumo de consumo</h5>
<table class="table-fatura">
    <thead>
        <tr>
            <th style="padding-left: 0">Serviço</th>
            <th style="text-align: right">Valor unitário(R$)</th>
            <th style="text-align: right">Quantidade</th>
            <th style="text-align: right">Total(R$)</th>
        </tr>
    </thead>
    <tbody>
        <?php $qtd_resumo = 0; $total_resumo = 0; ?>
        <?php foreach($itens_resumo as $item_resumo): ?>
            <?php $qtd_resumo += (int)$item_resumo->qtd; ?>
            <?php $total_resumo += (float)$item_resumo->total; ?>
            <tr>
                <td style="padding-left: 0"><?php echo htmlspecialchars((string)$item_resumo->nome, ENT_QUOTES, 'UTF-8'); ?></td>
                <td class="text-right"><?php echo dinheiro($item_resumo->valor); ?></td>
                <td class="text-right"><?php echo $item_resumo->qtd; ?></td>
                <td class="text-right"><?php echo dinheiro($item_resumo->total); ?></td>
            </tr>
        <?php endforeach; ?>
        <tr>
            <td colspan="2" style="padding-left: 0;border-bottom: none;"><strong>Total de consultas</strong></td>
            <td class="text-right" style="border-bottom: none;"><strong><?php echo $qtd_resumo; ?></strong></td>
            <td class="text-right" style="border-bottom: none;"><strong><?php echo dinheiro($total_resumo); ?></strong></td>
        </tr>
    </tbody>
</table>

<h5 style="margin: 18px 0 6px; font-family: Verdana,sans-serif;">Detalhamento dos lançamentos</h5>
<table class="table-fatura">
    <thead>
        <tr>
            <th style="padding-left: 0">Data</th>
            <th>Hora</th>
            <th>Serviço</th>
            <th>Dados Utilizados</th>
            <th>Valor(R$)</th>
            <th>Franquia(R$)</th>
            <th>Saldo(R$)</th>
        </tr>
    </thead>
    <tbody>
        <?php $franquia = $fatura->mensalidade; $total = 0; ?>
        <?php foreach($itens as $index => $item): ?>
            <?php if($franquia>0) $franquia -= $item->valor; ?>
            <?php if($franquia<=0) $franquia = 0; ?>
            <?php $total += $item->valor; ?>
            <tr>
                <td style="padding-left: 0"><?php echo date('d/m/Y',strtotime($item->data)); ?></td>
                <td><?php echo date('H:i:s',strtotime($item->data)); ?></td>
                <td>
                    <?php echo $item->nome; ?>
                    <?php if(isset($item->conteudo) && trim((string)$item->conteudo)!==''): ?>
                        <br><small style="color: #666;">Inclui: <?php echo htmlspecialchars((string)$item->conteudo, ENT_QUOTES, 'UTF-8'); ?></small>
                    <?php endif; ?>
                </td>
                <td><?php echo $item->descricao; ?></td>
                <td class="text-right"><?php echo dinheiro($item->valor); ?></td>
                <td class="text-right"><?php echo dinheiro($franquia); ?></td>
                <td class="text-right"><?php if($total>$cliente->franquia) echo dinheiro($total); else echo '0,00'; ?></td>
            </tr>
        <?php endforeach; ?>

            <tr><td colspan="7" style="padding-top: 20px"></td></tr>
            <?php $total += ($fatura->mensalidade-$fatura->franquia); ?>
            <?php if($total<$fatura->mensalidade) $total = $fatura->mensalidade; ?>

            <tr>
                <td colspan="4" style="padding-left: 0">Mensalidade Fixa</td>
                <td class="text-right"><?php echo dinheiro($fatura->mensalidade); ?></td>
                <td></td>
                <td class="text-right"><?php echo dinheiro($total); ?></td>
            </tr>

            <?php if($fatura->credito>0): ?>
            <tr>
                <td colspan="4" style="padding-left: 0">Desconto (Crédito)</td>
                <td class="text-right"><?php echo dinheiro($fatura->credito); ?></td>
                <td></td>
                <td class="text-right"><?php echo dinheiro(abs($total - $fatura->credito)); ?></td>
            </tr>
            <?php endif; ?>

            <tr>
                <td colspan="6" style="padding-left: 0;border-bottom: none;"><strong>Total</strong></td>
                <td class="text-right" style="border-bottom: none;"><strong><?php
                    if($fatura->credito>0)
                        echo dinheiro(abs($total - $fatura->credito));
                    else
                        echo dinheiro($total);
                ?></strong></td>
            </tr>
    </tbody>
</table>
