FROM python:3.13-slim

WORKDIR /app

COPY server.py index.html styles.css ./

ENV PORT=8000
ENV DATABASE_PATH=/data/pos_db.sqlite3

EXPOSE 8000

CMD ["python", "server.py"]
