
## Database

```shell
sudo apt update
sudo apt install postgresql-18-pgvector
```

```shell
# 1. Créer la base de données directement depuis le shell Linux
sudo -u postgres createdb memory_project

# 2. Entrer dans la base et activer l'extension en une commande
sudo -u postgres psql -d memory_project -c "CREATE EXTENSION vector;"
```


```shell
sudo -u postgres psql
```
```sql
ALTER USER postgres WITH PASSWORD 'your_strong_password';
```
```shell
sudo find /etc/postgresql -name pg_hba.conf
sudo vim /etc/postgresql/18/main/pg_hba.conf # 
```
change "peer" to "md5"
```
sudo systemctl restart postgresql
```


