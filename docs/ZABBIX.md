# Preparar o Zabbix

O Zabbix coleta tudo o que o plugin mostra. Este guia leva do zero até o token de API que o plugin usa. Feito no Zabbix 7.0. O nome original em inglês de cada menu está entre parênteses.

## Resumo

1. Liberar o SNMP nas impressoras.
2. Importar os templates.
3. Cadastrar as impressoras.
4. Criar a conta de API somente leitura e o token.
5. Informar a URL e o token no plugin.

## 1. Liberar o SNMP

Ative o SNMP v2c na página de administração de cada impressora e libere UDP 161 entre o servidor do Zabbix e elas. Teste a partir do servidor do Zabbix:

```bash
snmpwalk -v2c -c SUA_COMMUNITY IP_DA_IMPRESSORA 1.3.6.1.2.1.43.11.1.1
```

Devem aparecer linhas com `43.11.1.1.9.1`. Se der tempo esgotado, confira a community, o SNMP da impressora e o firewall.

Em **Administração > Macros** (*Administration > Macros*), crie `{$SNMP_COMMUNITY}` com a community das impressoras.

## 2. Importar os templates

Em **Coleta de dados > Templates > Importar** (*Data collection > Templates > Import*):

| Arquivo da pasta `zabbix/` | Para quais impressoras |
|---|---|
| `zbx_template_impressoras_toner.yaml` | todas: níveis, número de série, modelo, páginas e alertas |
| `zbx_template_ricoh_contadores.yaml` | só Ricoh: contadores detalhados |

O plugin procura os itens pela chave. Se usar outro template, mantenha estas:

| Chave ou tag | Uso no plugin |
|---|---|
| `printer.serial` | encontrar a impressora no GLPI |
| `printer.supply.pct[...]` | nível em %. O nome do item deve ser `Descrição do suprimento: restante` |
| `printer.model`, `printer.pagecount` | modelo e total de páginas |
| `ricoh.counter[código]` | contadores detalhados |
| tag `scope` = `toner` no trigger | alertas do pop-up |

## 3. Cadastrar as impressoras

Crie o grupo de hosts **Impressoras**. Em **Coleta de dados > Hosts > Criar host** (*Data collection > Hosts*), para cada impressora:

- **Grupo:** Impressoras.
- **Interface:** SNMP, com o IP da impressora, porta 161, versão 2 e community `{$SNMP_COMMUNITY}`.
- **Templates:** *Impressoras - Toner por SNMP*. Nas Ricoh, também *Impressoras Ricoh - Contadores por SNMP*.

Para achar muitas impressoras de uma vez, use uma regra de descoberta com SNMPv2 e o OID `1.3.6.1.2.1.43.5.1.1.17.1` (número de série).

Confira em **Monitoramento > Dados recentes** (*Monitoring > Latest data*). Os níveis aparecem em até 5 minutos; número de série e contadores, em até 1 hora.

## 4. Criar a conta de API

A conta só lê, só enxerga as impressoras e não entra na tela do Zabbix.

**Função** (*Users > User roles*):

- Nome: `API somente leitura (toner)`. Tipo: *User*.
- Desmarque o acesso padrão às telas, aos módulos e às ações.
- Acesso à API: ativado, em modo **lista de permissão** (*Allow list*), com apenas estes métodos:

```
problem.get
item.get
```

**Grupo de usuários** (*Users > User groups*):

- Nome: `GLPI (leitura)`. Acesso à interface: **Desativado**.
- Permissões de host: grupo **Impressoras**, somente **Leitura**.

**Usuário** (*Users > Users*): `glpi-toner`, com a função e o grupo acima.

**Token** (*Users > API tokens*):

- Crie um token para o usuário `glpi-toner`, com data de validade.
- Copie o valor na hora: o Zabbix só mostra uma vez.
- Anote a data. Quando o token vence, o pop-up, os níveis e o relatório param.

## 5. Informar no plugin

No GLPI, em **Configurar > Plug-ins > Toner Monitor for Zabbix**, informe:

- **URL do Zabbix:** o endereço até a pasta do Zabbix, por exemplo `https://zabbix.exemplo.com/zabbix`. O plugin acrescenta `/api_jsonrpc.php`.
- **Token:** o valor copiado.

Clique em **Salvar e testar conexão** e depois em **Sincronizar níveis e contadores agora**.

## Ajustar os limites

Os limites são macros do template e podem mudar por impressora, na aba **Macros** do host.

| Macro | Padrão | Função |
|---|---|---|
| `{$TONER.WARN}` | 15 | % do alerta "Toner acabando" |
| `{$TONER.CRIT}` | 5 | % do alerta "Trocar agora" |
| `{$TONER.INTERVAL}` | 5m | intervalo de leitura |
| `{$TONER.NODATA}` | 30m | tempo sem resposta até alertar |

O limite do dashboard do GLPI é outro e fica na configuração do plugin. Use o mesmo valor nos dois.

## Se parar de atualizar

1. **O endereço do Zabbix mudou?** Atualize a URL no plugin. Se for IP, prefira um nome de DNS ou IP fixo.
2. **O token venceu?** Veja a validade e o último acesso em *API tokens*. Com tudo certo, o último acesso é de poucos minutos atrás.
3. **A impressora responde?** Veja o alerta "sem resposta SNMP".
4. **As ações automáticas rodam?** No GLPI, abra **Configurar > Ações automáticas > syncLevels** e veja os logs.

Impressoras de tanque de tinta costumam não informar o nível (código -3). Nesses casos não há % nem alerta.
