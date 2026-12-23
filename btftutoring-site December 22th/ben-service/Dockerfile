FROM ubuntu:24.04
ARG BEN_REVISION=72653ec1b5c17116faea229e9b975ea5622aa1f7
ENV DEBIAN_FRONTEND=noninteractive PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 \
    BEN_HOME=/opt/ben CUDA_VISIBLE_DEVICES="" TF_CPP_MIN_LOG_LEVEL=3 \
    TF_NUM_INTRAOP_THREADS=1 TF_NUM_INTEROP_THREADS=1 OMP_NUM_THREADS=1 OPENBLAS_NUM_THREADS=1
RUN apt-get update && apt-get install -y --no-install-recommends \
    python3.12 python3-pip python3-gdbm python3-dev build-essential git git-lfs \
    ca-certificates libboost-thread1.83.0 libgomp1 \
    && rm -rf /var/lib/apt/lists/*
RUN git init /opt/ben && cd /opt/ben \
    && git remote add origin https://github.com/lorserker/ben.git \
    && git fetch --depth=1 origin ${BEN_REVISION} && git checkout --detach FETCH_HEAD \
    && git lfs pull
RUN python3.12 -m pip install --break-system-packages --no-cache-dir -r /opt/ben/requirements.txt
WORKDIR /opt/gateway
COPY gateway.py prepare.py start.py ./
RUN python3.12 prepare.py /opt/ben
# Build fails early if the upstream vendored DDS extension cannot load on Python 3.12.
RUN cd /opt/ben/src && python3.12 -c "from ddsolver.ddsolver import DDSolver; print(DDSolver(max_threads=1).version())"
EXPOSE 10000
CMD ["python3.12", "/opt/gateway/start.py"]
