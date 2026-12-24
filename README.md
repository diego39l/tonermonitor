<img src="logo.png" alt="" width="96" align="right">

# Toner Monitor for Zabbix

Plugin para o GLPI que traz do Zabbix os níveis de toner e os contadores das impressoras, e avisa a equipe quando um suprimento está acabando.

*English: brings printer supply levels and page counters from Zabbix into GLPI, warns technicians when toner is low and e-mails a monthly meter reading to your supplier. The interface is in Brazilian Portuguese.*

## De onde vêm os dados

**Todas as informações são coletadas pelo Zabbix.** O Zabbix lê as impressoras por SNMP, e o plugin busca essas leituras pela API do Zabbix e grava no GLPI:

`Impressoras → SNMP → Zabbix → API → Toner Monitor → GLPI`

O plugin não se comunica com as impressoras. Sem um Zabbix configurado e funcionando, ele não mostra níveis, contadores nem alertas.

## O que faz

- **Pop-up de aviso:** mostra uma vez por login os alertas de toner abertos no Zabbix. Só aparece na interface padrão (técnicos).
- **Níveis na impressora:** a cada 5 minutos grava no GLPI o nível de toner, tinta e cilindro.
- **Contadores de páginas:** grava o total e, nas Ricoh, também preto e branco, colorido, cópias e impressões.
- **Dashboard:** quatro cartões no grupo *Impressoras*: toner baixo, níveis, suprimentos abaixo do limite e contador de páginas.
- **Relatório mensal ao fornecedor:** envia por e-mail a leitura dos contadores, com planilha CSV anexa, no dia escolhido.

## Requisitos

| Item | Versão |
|---|---|
| GLPI | 12.0 (em uso no 12.0.3). O plugin aceita o 11, mas não foi testado nele |
| PHP | extensão `curl` |
| Zabbix | 7.0, lendo as impressoras por SNMP |

## O que fazer no Zabbix

Passo a passo completo em **[docs/ZABBIX.md](docs/ZABBIX.md)**. Em resumo:

1. Libere o SNMP nas impressoras.
2. Importe os templates da pasta [`zabbix/`](zabbix/).
3. Cadastre as impressoras no grupo **Impressoras**.
4. Crie uma conta de API **somente leitura**, limitada aos métodos `problem.get` e `item.get`, e gere um token para ela.

## Instalação

```bash
cd /var/www/glpi/plugins
tar xzf /caminho/tonermonitor-1.3.0.tar.gz
chown -R www-data:www-data tonermonitor
cd /var/www/glpi
sudo -u www-data php bin/console plugin:install --username=glpi tonermonitor
sudo -u www-data php bin/console plugin:activate tonermonitor
sudo -u www-data php bin/console cache:clear
```

A pasta precisa se chamar `tonermonitor`.

## Configuração

1. Prepare o Zabbix e gere o token de API ([docs/ZABBIX.md](docs/ZABBIX.md)).
2. No GLPI, abra **Configurar > Plug-ins** e clique na engrenagem de **Toner Monitor**.
3. Informe a URL do Zabbix e o token, e clique em **Salvar e testar conexão**.
4. Clique em **Sincronizar níveis e contadores agora**.
5. Se alguma impressora ficar sem correspondência, corrija o número de série no cadastro ou use o **Vínculo manual** (`NUMERODESERIE=ID`).
6. Para o relatório mensal, preencha empresa, fornecedor, e-mails e dia. Use **Salvar e pré-visualizar** antes do primeiro envio.

As ações automáticas são `syncLevels` (a cada 5 minutos) e `sendCounters` (verificação diária, entre 8h e 18h). As duas dependem do cron do GLPI.

## Segurança

- O token fica criptografado no banco (GLPIKey) e não aparece na tela.
- A consulta do pop-up tem cache de 60 segundos por sessão.
- Detalhes de erro só aparecem para quem administra o GLPI.
- Use HTTPS no Zabbix e mantenha a validação do certificado ativa.

## Problemas comuns

| Mensagem | O que verificar |
|---|---|
| Sem conexão com o Zabbix | se o endereço do Zabbix mudou, URL, firewall e acesso do servidor do GLPI ao Zabbix |
| Zabbix: Not authorized | token vencido ou usuário sem permissão nas impressoras |
| Sem correspondência pelo número de série | número de série no GLPI, ou use o vínculo manual |
| Nenhum e-mail de fornecedor válido | endereços na configuração do relatório |

## Migração do plugin antigo

Só para quem usava o **Alertas de toner** (`rzktoner`). Faça backup do banco e siga esta ordem:

1. Desative o antigo: `sudo -u www-data php bin/console plugin:deactivate rzktoner`.
2. Instale e ative o `tonermonitor`. A configuração é copiada, e os cartões dos dashboards passam para o nome novo.
3. Confira tudo e só então desinstale o antigo.

## Desinstalação

Remove as configurações do plugin e as ações automáticas. Os níveis e contadores já gravados nas impressoras continuam no GLPI.

## Licença e autor

Distribuído sob a **GPLv3 ou posterior** (veja [LICENSE](LICENSE)). Autor: **Diego Barros**.
