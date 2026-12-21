FROM python:3.14.11-slim@sha256:f184ac0582d6fbb935f7398493e0e2dc0a378afb0ee0ce9fe9cf42529e419f76

COPY requirements.txt /opt/requirements.txt
RUN pip install --no-cache-dir --no-deps --root-user-action=ignore --disable-pip-version-check -r /opt/requirements.txt

ADD --checksum=sha256:3a97a3e71662b101adb21f1c84ac7a26c007ebfd21e173e1ee4390c2509c570b https://files.pythonhosted.org/packages/aa/c3/fdc6b94a9f27189134a9f56048a432c33f17a3bf134b591a0dfb023d66c6/aioquic-1.10.0.tar.gz /opt/aioquic-1.10.0.tar.gz
RUN tar -xzf /opt/aioquic-1.10.0.tar.gz -C /opt aioquic-1.10.0/examples && rm /opt/aioquic-1.10.0.tar.gz

WORKDIR /opt/aioquic-1.10.0/examples
ENTRYPOINT ["python", "http3_server.py"]
