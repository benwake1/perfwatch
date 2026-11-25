.PHONY: install demo up down logs ps shell artisan crux lab flush backup test deploy rollback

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

a11y-self:      ## Scan PerfWatch's own pages for accessibility: make a11y-self url="http://app:8080/share/<token>?to=/sites/1/accessibility"
	docker compose run --rm --no-deps -e LAB_ALLOW_PRIVATE_HOSTS=app lab-worker node self-scan.js $(url)

test:           ## Run the feature tests (own ClickHouse database, in-memory SQLite)
	docker compose --profile test run --rm --build test

deploy:         ## Ship the committed code to the server in deploy/target (rolls back if unhealthy)
	./deploy/update.sh

rollback:       ## Put the previous release back on the server
	./deploy/update.sh --rollback
