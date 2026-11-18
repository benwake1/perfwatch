.PHONY: install demo up down logs ps shell artisan crux lab flush backup

install:        ## Create .env, build and start everything
	./install.sh

demo:           ## Install and load a demo site with synthetic data
	./install.sh --demo

up:
	docker compose up -d --build

down:
	docker compose down

logs:
	docker compose logs -f --tail=100

ps:
	docker compose ps

shell:          ## Shell inside the app container
	docker compose exec app sh

artisan:        ## make artisan cmd="perf:site Main https://www.example.com"
	docker compose exec app php artisan $(cmd)

crux:           ## Pull CrUX data now
	docker compose exec app php artisan perf:crux

lab:            ## Queue lab tests for every site now
	docker compose exec app php artisan perf:lab --now

flush:          ## Move buffered beacons into ClickHouse now
	docker compose exec app php artisan perf:flush

backup:         ## Back up Postgres and ClickHouse (server)
	./deploy/backup.sh
