# RHINO

## Executar localmente

1. Copie `.env.example` para `.env` e defina uma senha local forte em `DB_PASSWORD`.
2. Execute `docker compose up --build -d`.
3. Acesse a loja em http://localhost:8080.

O PostgreSQL fica disponível somente na máquina local, na porta `5433`. O arquivo
`rhino_banco_dados.sql` cria as tabelas e dados de demonstração automaticamente
na primeira inicialização do volume. A aplicação usa as credenciais de `.env`;
não compartilhe esse arquivo nem o envie ao Git.

Para parar e manter os dados, execute `docker compose stop`. Para iniciar novamente,
execute `docker compose start`.

## Artes da loja

Os banners e a tabela de medidas ficam em `assets/`. Para trocar uma arte, substitua
o arquivo correspondente mantendo o mesmo nome e reconstrua o site com
`docker compose up --build -d web`.

## Limitações desta versão

O checkout ainda não cria pedidos nem inicia pagamentos. Os tokens de Mercado Livre
e Shopee são opcionais e não estão configurados por padrão; os IDs de anúncios
presentes nos dados de demonstração também são fictícios. Esta configuração é para
desenvolvimento local; antes de publicar na internet, substitua esses IDs, proteja
os webhooks, configure HTTPS e conclua a integração de pagamento.
